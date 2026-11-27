<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ApplicantListRequest;
use App\Http\Requests\Api\V1\StoreApplicationRequest;
use App\Http\Resources\V1\ApplicantResource;
use App\Http\Resources\V1\MyApplicationResource;
use App\Http\Resources\V1\TaskResource;
use App\Models\Task;
use App\Models\User;
use App\Services\ApplicationService;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * @group Applications
 *
 * Applying to tasks and choosing a worker.
 */
class TaskApplicationController extends Controller
{
    /**
     * Apply to a task
     *
     * Multipart form. Once per task, while it is open, clean, taking
     * applications and before its deadline; at most 15 pending applicants (the
     * 15th closes applications as full). Phone numbers, links and emails in
     * the note are hidden. The optional lat and lng are used only to measure
     * the distance to the task's approximate point and are never stored.
     * Photos are re-encoded without EXIF and shown through 30-minute signed
     * URLs to you and the poster. 20 applies and withdrawals per user per hour.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam earliest_start_at string required When you can start, ISO 8601 with a zone; a time before now means now. Example: 2026-10-29T01:00:00Z
     * @bodyParam note string A short note to the poster, at most 300 characters. Example: Kaya ko po ito bukas ng umaga.
     * @bodyParam lat number Your latitude, sent with lng. Example: 9.3068
     * @bodyParam lng number Your longitude, sent with lat. Example: 123.3054
     * @bodyParam photos file[] Up to 3 photos of similar past work: jpg, png or webp, at most 5 MB each. No-example
     *
     * @response 201 {"data": {"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "status": "pending", "note": "Kaya ko po ito bukas ng umaga.", "earliest_start_at": "2026-10-29T01:00:00Z", "photos": [{"url": "http://localhost:8000/api/v1/applications/01JBG2A7K3M5N7P9Q1R3S5T7V9/photos/0?expires=1761620400&signature=3f1c...", "sort": 0}], "poster_questions": 0, "worker_questions": 0, "max_questions": 3, "task": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "points": 300, "deadline_at": "2026-10-31T09:00:00Z"}, "created_at": "2026-10-28T05:12:00Z", "decided_at": null}}
     * @response 403 {"message": "You can't apply again to a task you dropped out of.", "code": "RELEASED_FROM_TASK", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "You already applied to this task.", "code": "ALREADY_APPLIED", "errors": {"application": "01JBG2A7K3M5N7P9Q1R3S5T7V9"}}
     * @response 409 {"message": "This task is no longer taking applications.", "code": "APPLICATIONS_CLOSED", "errors": {"reason": "full"}}
     * @response 409 {"message": "The deadline for this task has passed.", "code": "DEADLINE_PASSED", "errors": {}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["note"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreApplicationRequest $request, Task $task, ApplicationService $applications): JsonResponse
    {
        /** @var User $worker */
        $worker = $request->user();
        /** @var array{earliest_start_at: string, note?: string|null, lat?: float|int|string|null, lng?: float|int|string|null} $data */
        $data = $request->safe()->except('photos');

        $application = $applications->apply($worker, $task, $data, $request->photos());

        return (new MyApplicationResource($application))->response()->setStatusCode(201);
    }

    /**
     * List the applicants
     *
     * Poster only. The whole list in one response (at most 16 rows). Workers
     * in good standing come first, then the chosen sort applies. sort:
     * best_match (default), rating, experience (jobs in this category, then all
     * jobs), nearest (by distance_band: under_1_km, 1_3_km, 3_5_km, over_5_km,
     * then no location) or earliest; ties go to who applied first.
     * status=active (default) lists pending and accepted; all adds not
     * selected. verified_only keeps ID-verified workers; min_rating keeps
     * workers rated that many stars or more.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @queryParam sort string best_match, rating, experience, nearest or earliest. Example: best_match
     * @queryParam status string active or all. Example: active
     * @queryParam verified_only boolean Only ID-verified workers. Example: 0
     * @queryParam min_rating integer 1 to 5. Example: 4
     *
     * @response 200 {"data": [{"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "status": "pending", "note": "Kaya ko po ito bukas ng umaga.", "earliest_start_at": "2026-10-29T01:00:00Z", "distance_band": "under_1_km", "category_done": 3, "shortlisted": false, "photos": [], "poster_questions": 0, "worker_questions": 0, "max_questions": 3, "worker": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ben S.", "photo_url": null, "verified": true, "rating_avg": "4.8", "rating_count": 12, "tasks_done": 21}, "created_at": "2026-10-28T05:12:00Z", "decided_at": null}], "meta": {"sort": "best_match", "count": 1, "shortlist_count": 0, "max_shortlist": 5}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function index(ApplicantListRequest $request, Task $task): JsonResponse
    {
        $applicants = $request->applicantList()->get();

        return new JsonResponse([
            'data' => ApplicantResource::collection($applicants)->resolve($request),
            'meta' => [
                'sort' => $request->sort(),
                'count' => $applicants->count(),
                'shortlist_count' => $task->shortlist_count,
                'max_shortlist' => (int) Settings::get('limits.max_shortlist'),
            ],
        ]);
    }

    /**
     * Close applications
     *
     * Poster only, while the task is open. No one can apply after this, and it
     * can't be undone; you can still pick from the pending applicants. Closing
     * again answers 200 and changes nothing. 60 decisions per user per hour.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @response 200 scenario="The task, as on GET /tasks/{ulid}, with applications_open false and applications_closed_reason poster_closed" {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "status": "open", "applications_open": false, "applications_closed_reason": "poster_closed"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "This task can no longer be changed this way.", "code": "INVALID_TRANSITION", "errors": {"status": "assigned"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function close(Task $task, ApplicationService $applications): TaskResource
    {
        Gate::authorize('closeApplications', $task);

        return new TaskResource($applications->closeApplications($task));
    }
}

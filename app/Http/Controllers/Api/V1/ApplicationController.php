<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ShortlistApplicationRequest;
use App\Http\Requests\Api\V1\StoreApplicationMessageRequest;
use App\Http\Resources\V1\ApplicantResource;
use App\Http\Resources\V1\ApplicationMessageResource;
use App\Http\Resources\V1\MyApplicationResource;
use App\Http\Resources\V1\TaskResource;
use App\Models\Application;
use App\Models\User;
use App\Services\ApplicationService;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * @group Applications
 */
class ApplicationController extends Controller
{
    /**
     * Show an application
     *
     * The applicant sees their own view (no distance, star or score); the
     * task's poster sees the applicant view with the worker block. Anyone else
     * gets 404.
     *
     * @authenticated
     *
     * @urlParam ulid string required The application ulid. Example: 01JBG2A7K3M5N7P9Q1R3S5T7V9
     *
     * @response 200 scenario="As the applicant" {"data": {"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "status": "pending", "note": "Kaya ko po ito bukas ng umaga.", "earliest_start_at": "2026-10-29T01:00:00Z", "photos": [], "poster_questions": 0, "worker_questions": 0, "max_questions": 3, "task": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "points": 300, "deadline_at": "2026-10-31T09:00:00Z"}, "created_at": "2026-10-28T05:12:00Z", "decided_at": null}}
     * @response 200 scenario="As the poster" {"data": {"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "status": "pending", "note": "Kaya ko po ito bukas ng umaga.", "earliest_start_at": "2026-10-29T01:00:00Z", "distance_band": "under_1_km", "category_done": 3, "shortlisted": false, "photos": [], "poster_questions": 0, "worker_questions": 0, "max_questions": 3, "worker": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ben S.", "photo_url": null, "verified": true, "rating_avg": "4.8", "rating_count": 12, "tasks_done": 21}, "created_at": "2026-10-28T05:12:00Z", "decided_at": null}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function show(Request $request, Application $application): MyApplicationResource|ApplicantResource
    {
        Gate::authorize('view', $application);
        /** @var User $viewer */
        $viewer = $request->user();

        return $viewer->id === $application->worker_id
            ? new MyApplicationResource($application->load(['task', 'photos']))
            : new ApplicantResource($application->load(['worker.stats', 'photos']));
    }

    /**
     * Withdraw my application
     *
     * Only while it is pending. A retry answers 204 again and changes nothing.
     * A task closed as full opens again when a slot frees up. You can't apply
     * to the same task again. 20 applies and withdrawals per user per hour.
     *
     * @authenticated
     *
     * @urlParam ulid string required The application ulid. Example: 01JBG2A7K3M5N7P9Q1R3S5T7V9
     *
     * @response 204 scenario="Withdrawn"
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "This application is no longer pending.", "code": "APPLICATION_NOT_PENDING", "errors": {"status": "accepted"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function destroy(Request $request, Application $application, ApplicationService $applications): Response
    {
        Gate::authorize('withdraw', $application);
        /** @var User $worker */
        $worker = $request->user();

        $applications->withdraw($worker, $application);

        return response()->noContent();
    }

    /**
     * Star an applicant
     *
     * Poster only, for a pending application while the task is open (also
     * after applications were closed). Send the value you want, so a retry
     * can't flip it back. At most 5 starred. The applicant never sees the
     * star. 60 decisions per user per hour.
     *
     * @authenticated
     *
     * @urlParam application_ulid string required The application ulid. Example: 01JBG2A7K3M5N7P9Q1R3S5T7V9
     *
     * @bodyParam shortlisted boolean required true to star, false to remove the star. Example: true
     *
     * @response 200 {"data": {"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "shortlisted": true, "shortlist_count": 1, "max_shortlist": 5}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "You have reached the limit for this.", "code": "LIMIT_REACHED", "errors": {"limit": "max_shortlist", "max": 5}}
     * @response 409 {"message": "This application is no longer pending.", "code": "APPLICATION_NOT_PENDING", "errors": {"status": "withdrawn"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function shortlist(ShortlistApplicationRequest $request, Application $application, ApplicationService $applications): JsonResponse
    {
        $application = $applications->setShortlisted($application, $request->boolean('shortlisted'));

        return new JsonResponse(['data' => [
            'ulid' => $application->ulid,
            'shortlisted' => $application->shortlisted,
            'shortlist_count' => $application->task->shortlist_count,
            'max_shortlist' => (int) Settings::get('limits.max_shortlist'),
        ]]);
    }

    /**
     * List the questions
     *
     * The questions between the poster and this applicant, oldest first, with
     * how many each side has asked. Both sides can still read them after the
     * pick.
     *
     * @authenticated
     *
     * @urlParam application_ulid string required The application ulid. Example: 01JBG2A7K3M5N7P9Q1R3S5T7V9
     *
     * @response 200 {"data": [{"from": "worker", "body": "Pwede po ba 7am?", "created_at": "2026-10-28T05:20:00Z"}, {"from": "poster", "body": "Oo naman.", "created_at": "2026-10-28T05:31:00Z"}], "meta": {"poster_questions": 1, "worker_questions": 1, "max_questions": 3}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function messages(Request $request, Application $application): JsonResponse
    {
        Gate::authorize('view', $application);

        $messages = $application->messages()->orderBy('created_at')->orderBy('id')->get();
        $messages->each->setRelation('application', $application);

        return new JsonResponse([
            'data' => ApplicationMessageResource::collection($messages)->resolve($request),
            'meta' => $this->questionCounts($application),
        ]);
    }

    /**
     * Ask a question
     *
     * Before the pick, the poster and the applicant may each send up to 3
     * short messages. Phone numbers, links and emails are hidden. The other
     * side is told, without the text. 30 messages per user per hour.
     *
     * @authenticated
     *
     * @urlParam application_ulid string required The application ulid. Example: 01JBG2A7K3M5N7P9Q1R3S5T7V9
     *
     * @bodyParam body string required At most 300 characters. Example: Pwede po ba 7am?
     *
     * @response 201 {"data": {"from": "worker", "body": "Pwede po ba 7am?", "created_at": "2026-10-28T05:20:00Z"}, "meta": {"poster_questions": 0, "worker_questions": 1, "max_questions": 3}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "You have reached the limit for this.", "code": "LIMIT_REACHED", "errors": {"limit": "max_questions", "max": 3}}
     * @response 409 {"message": "Questions close once a worker is picked.", "code": "INVALID_TRANSITION", "errors": {"status": "assigned"}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["body"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function storeMessage(StoreApplicationMessageRequest $request, Application $application, ApplicationService $applications): JsonResponse
    {
        /** @var User $sender */
        $sender = $request->user();
        $message = $applications->postMessage($sender, $application, (string) $request->validated('body'));

        return new JsonResponse([
            'data' => (new ApplicationMessageResource($message))->resolve($request),
            'meta' => $this->questionCounts($message->application),
        ], 201);
    }

    /**
     * @return array{poster_questions: int, worker_questions: int, max_questions: int}
     */
    private function questionCounts(Application $application): array
    {
        return [
            'poster_questions' => $application->poster_questions,
            'worker_questions' => $application->worker_questions,
            'max_questions' => (int) Settings::get('limits.max_questions'),
        ];
    }

    /**
     * Pick this worker
     *
     * Poster only, for a pending application while the task is open, clean and
     * before its deadline (also after applications were closed). The task is
     * assigned to the worker, every other pending applicant is told they were
     * not selected, and the exact pin becomes visible to the worker. No points
     * move. Sending the same pick again answers 200 and changes nothing. 60
     * decisions per user per hour.
     *
     * @authenticated
     *
     * @urlParam application_ulid string required The application ulid. Example: 01JBG2A7K3M5N7P9Q1R3S5T7V9
     *
     * @response 200 scenario="The task, as on GET /tasks/{ulid}, now assigned with the worker block" {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "status": "assigned", "applicant_count": 0, "applications_open": false, "applications_closed_reason": "accepted", "my_role": "poster", "worker": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ben S.", "photo_url": null, "verified": true, "rating_avg": "4.8", "rating_count": 12}}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "This task can no longer be changed this way.", "code": "INVALID_TRANSITION", "errors": {"status": "assigned"}}
     * @response 409 {"message": "This application is no longer pending.", "code": "APPLICATION_NOT_PENDING", "errors": {"status": "withdrawn"}}
     * @response 409 {"message": "This task is under review.", "code": "TASK_UNDER_REVIEW", "errors": {}}
     * @response 409 {"message": "The deadline for this task has passed.", "code": "DEADLINE_PASSED", "errors": {}}
     * @response 409 {"message": "This worker can't take tasks right now.", "code": "WORKER_UNAVAILABLE", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function accept(Application $application, ApplicationService $applications): TaskResource
    {
        Gate::authorize('accept', $application);

        return new TaskResource($applications->accept($application));
    }
}

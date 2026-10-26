<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ShowTaskRequest;
use App\Http\Requests\Api\V1\StoreTaskRequest;
use App\Http\Resources\V1\TaskResource;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @group Tasks
 *
 * Posting and reading tasks.
 */
class TaskController extends Controller
{
    /**
     * Post a task
     *
     * Posts a task and locks its points in escrow. The fee, barangay and the
     * approximate point are set by the server. A retry with the same
     * Idempotency-Key and the same title, points, category and deadline returns
     * the first task with 200; with other values it gets 409. A review word holds
     * the task for moderation (moderation: held); a blocked word is refused.
     *
     * @authenticated
     *
     * @header Idempotency-Key required 8 to 64 letters, digits, dashes or underscores, new for each task. Example: 6f1c2a9e-3b7d-4e0a-9c51-2d8f4b7a1e03
     *
     * @bodyParam title string required 5 to 60 characters. Example: Hugas ng kotse sa Rizal Boulevard
     * @bodyParam description string required 20 to 1,000 characters. Example: Isang sedan, labas lang. May tubig at sabon dito.
     * @bodyParam category string required The key of an active category. Example: car_wash
     * @bodyParam points integer required At least limits.task_min (50) and at most the tier limit (1,000 for tier 1, 5,000 for tier 2). Example: 300
     * @bodyParam deadline_at string required ISO 8601, between 1 hour and 30 days from now. Example: 2026-10-28T09:00:00Z
     * @bodyParam lat number required The exact pin latitude. Private. Example: 9.30712
     * @bodyParam lng number required The exact pin longitude. Private. Example: 123.30891
     * @bodyParam location_source string required gps or manual. Example: gps
     * @bodyParam landmark string At most 120 characters. Private. Example: Blue gate beside the sari-sari store
     * @bodyParam address_text string At most 200 characters. Private. Example: Purok 3, Daro
     * @bodyParam barangay string A barangay key, used only when it is active and reaches the pin. Example: daro
     *
     * @response 201 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "description": "Isang sedan, labas lang. May tubig at sabon dito.", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "fee": 15, "worker_receives": 285, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.30889, "lng": 123.30702, "radius_m": 300}, "distance_km": null, "deadline_at": "2026-10-28T09:00:00Z", "status": "open", "moderation": "clean", "applicant_count": 0, "applications_open": true, "photos": [], "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "my_role": "poster", "location": {"lat": 9.30712, "lng": 123.30891, "landmark": "Blue gate beside the sari-sari store", "address_text": "Purok 3, Daro"}, "cancel_reason": null, "cancelled_at": null, "created_at": "2026-10-26T03:14:00Z"}}
     * @response 403 {"message": "Complete your profile before posting a task.", "code": "TIER_TOO_LOW", "errors": {}}
     * @response 409 {"message": "You already have 5 open tasks.", "code": "LIMIT_REACHED", "errors": {"limit": "max_open_tasks_per_user", "max": 5}}
     * @response 409 {"message": "Not enough points for this operation.", "code": "INSUFFICIENT_POINTS", "errors": {}}
     * @response 422 {"message": "Your account tier can offer up to 1,000 points.", "code": "POINTS_OVER_TIER_LIMIT", "errors": {"points": ["Your account tier can offer up to 1,000 points."], "max": 1000}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["description"]}}
     * @response 422 {"message": "That spot is outside the area we serve.", "code": "OUTSIDE_SERVICE_AREA", "errors": {}}
     */
    public function store(StoreTaskRequest $request, TaskService $tasks): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->safe()->except('idempotency_key');

        [$task, $created] = $tasks->create($user, $data, $request->validated('idempotency_key'));

        return (new TaskResource($task))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Show a task
     *
     * Anyone signed in sees a task while it is open and clean; the poster and
     * the accepted worker always see it. Others get 404. The exact pin
     * (location) is sent only to the poster, and to the accepted worker until
     * the pin is hidden after the job. moderation, cancel_reason and
     * cancelled_at are sent only to the poster.
     *
     * @authenticated
     *
     * @urlParam task string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @queryParam lat number Your latitude, for distance_km. Never stored. Example: 9.3068
     * @queryParam lng number Your longitude, sent together with lat. Example: 123.3054
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "description": "Isang sedan, labas lang. May tubig at sabon dito.", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "fee": 15, "worker_receives": 285, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.30889, "lng": 123.30702, "radius_m": 300}, "distance_km": 0.3, "deadline_at": "2026-10-28T09:00:00Z", "status": "open", "applicant_count": 0, "applications_open": true, "photos": [{"url": "http://localhost:8000/storage/tasks/01JBF6Q2M8R4T6V8X0Z2B4D6F8/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "sort": 0}], "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "my_role": null, "created_at": "2026-10-26T03:14:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(ShowTaskRequest $request, Task $task): TaskResource
    {
        return new TaskResource($task, $request->origin());
    }

    /**
     * Cancel a task
     *
     * Not available yet: cancelling arrives with the rest of Phase 4 (plan task 11).
     *
     * @authenticated
     *
     * @response 501 {"message": "Server error.", "code": "SERVER_ERROR", "errors": {}}
     */
    public function cancel(): never
    {
        throw new HttpException(501);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ShowTaskRequest;
use App\Http\Requests\Api\V1\StartTaskRequest;
use App\Http\Requests\Api\V1\StoreTaskRequest;
use App\Http\Requests\Api\V1\SubmitProofRequest;
use App\Http\Requests\Api\V1\TaskFeedRequest;
use App\Http\Requests\Api\V1\TaskQuoteRequest;
use App\Http\Requests\Api\V1\WithdrawFromTaskRequest;
use App\Http\Resources\V1\MyApplicationResource;
use App\Http\Resources\V1\TaskCardResource;
use App\Http\Resources\V1\TaskResource;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use App\Queries\TaskFeedQuery;
use App\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @group Tasks
 *
 * Posting and reading tasks.
 */
class TaskController extends Controller
{
    /**
     * Browse the feed
     *
     * Open tasks near you or newest first. Only open, clean tasks before their
     * deadline are listed, your own included (is_mine). With lat and lng the
     * feed is limited to radius_km (default 5) and sorted nearest first unless
     * sort=newest; distance_km is measured to each task's approximate point.
     * Without a location the sort is newest and distance_km is null. Tasks of
     * posters in good standing come first, then the chosen sort applies. Your
     * location is never stored. 120 requests per user per minute.
     *
     * @authenticated
     *
     * @queryParam lat number Your latitude; required with lng, radius_km or sort=nearest. Example: 9.3068
     * @queryParam lng number Your longitude, sent together with lat. Example: 123.3054
     * @queryParam radius_km integer 1, 3, 5 or 10; needs a location. Example: 3
     * @queryParam sort string nearest (needs a location) or newest. Example: nearest
     * @queryParam category string A category key. Example: car_wash
     * @queryParam barangay string A barangay key. Example: daro
     * @queryParam min_points integer Lowest offer, inclusive. Example: 100
     * @queryParam per_page integer 1 to 50, default 20. Example: 20
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": 0.3, "deadline_at": "2026-10-28T09:00:00Z", "applicant_count": 0, "applications_open": true, "cover_photo_url": null, "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "is_mine": false, "created_at": "2026-10-26T03:14:00Z"}], "meta": {"next_cursor": "vyQ0Z58PiZzIhc0gES61pw3ssYpOf1gfWLvOdbXBcS8QATOf6JIvHto61PWlHn6wF3-wNStGKX--K68IEWCiO-xecweR0Y7EBZNq04rgcR5JbKiU32YAy1d3Jzuwl4ij8ECRU1AjG3DTVe5dl-E6MwVa2A5RHY_w1mg7t8lpiXjbY7UrQAQ2T88KCBvI1A1dR6ahhuEPpy47sB2LF_JfGRsrqHrwoRHHAtv90MQqYS4otPHw", "per_page": 20}}
     * @response 422 {"message": "The lat field is required when sort is nearest.", "code": "VALIDATION_FAILED", "errors": {"lat": ["The lat field is required when sort is nearest."]}}
     * @response 422 scenario="Bad cursor" {"message": "The cursor is not valid for this list.", "code": "VALIDATION_FAILED", "errors": {"cursor": ["The cursor is not valid for this list."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function index(TaskFeedRequest $request): JsonResponse
    {
        $category = $request->validated('category');
        $barangay = $request->validated('barangay');
        $minPoints = $request->validated('min_points');

        $feed = new TaskFeedQuery(
            $request->origin(),
            $request->radiusMeters(),
            $request->sort(),
            $category === null ? null : Category::query()->where('key', $category)->value('id'),
            $barangay === null ? null : Barangay::query()->where('key', $barangay)->value('id'),
            $minPoints === null ? null : (int) $minPoints,
        );

        [$tasks, $next] = $feed->page($request->perPage(), $request->cursor());

        return new JsonResponse([
            'data' => TaskCardResource::collection($tasks)->resolve($request),
            'meta' => ['next_cursor' => $next, 'per_page' => $request->perPage()],
        ]);
    }

    /**
     * Post a task
     *
     * Posts a task and locks its points in escrow. The fee, barangay and the
     * approximate point are set by the server. A retry with the same
     * Idempotency-Key and the same title, points, category and deadline returns
     * the first task with 200; with other values it gets 409. A review word holds
     * the task for moderation (moderation: held); a blocked word is refused.
     * Posts and cancels share a budget of 20 per user per hour, refused posts
     * included.
     *
     * The Idempotency-Key header is required: 8 to 64 letters, digits, dashes or
     * underscores, new for each task.
     *
     * @authenticated
     *
     * @header Idempotency-Key 6f1c2a9e-3b7d-4e0a-9c51-2d8f4b7a1e03
     *
     * @bodyParam title string required 5 to 60 characters. Example: Hugas ng kotse sa Rizal Boulevard
     * @bodyParam description string required 20 to 1,000 characters. Example: Isang sedan, labas lang. May tubig at sabon dito.
     * @bodyParam category string required The key of an active category. Example: car_wash
     * @bodyParam points integer required At least limits.task_min (50) and at most the tier limit (1,000 for tier 1, 5,000 for tier 2). Example: 300
     * @bodyParam deadline_at string required ISO 8601, between 1 hour and 30 days from now. Example: 2026-10-28T09:00:00Z
     * @bodyParam lat number required The exact pin latitude. Private. Example: 9.3071
     * @bodyParam lng number required The exact pin longitude. Private. Example: 123.3089
     * @bodyParam location_source string required gps or manual. Example: gps
     * @bodyParam landmark string At most 120 characters. Private. Example: Blue gate beside the sari-sari store
     * @bodyParam address_text string At most 200 characters. Private. Example: Purok 3, Daro
     * @bodyParam barangay string A barangay key, used only when it is active and reaches the pin. Example: daro
     * @bodyParam proof_photos_required boolean Whether the worker's proof must carry 1 to 4 photos. False when omitted. Example: true
     *
     * @response 201 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "description": "Isang sedan, labas lang. May tubig at sabon dito.", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "fee": 15, "worker_receives": 285, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": null, "deadline_at": "2026-10-28T09:00:00Z", "status": "open", "moderation": "clean", "applicant_count": 0, "applications_open": true, "photos": [], "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "my_role": "poster", "location": {"lat": 9.3071, "lng": 123.3089, "landmark": "Blue gate beside the sari-sari store", "address_text": "Purok 3, Daro"}, "cancel_reason": null, "cancelled_at": null, "created_at": "2026-10-26T03:14:00Z", "worker": null, "my_application": null, "applications_closed_reason": null, "reopen_count": 0, "proof_photos_required": true, "started_at": null, "proof_submitted_at": null, "auto_release_at": null, "completed_at": null, "completed_by": null, "work": null, "checkin": null, "chat_channel": null}}
     * @response 200 scenario="Replayed Idempotency-Key" {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "description": "Isang sedan, labas lang. May tubig at sabon dito.", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "fee": 15, "worker_receives": 285, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": null, "deadline_at": "2026-10-28T09:00:00Z", "status": "open", "moderation": "clean", "applicant_count": 0, "applications_open": true, "photos": [], "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "my_role": "poster", "location": {"lat": 9.3071, "lng": 123.3089, "landmark": "Blue gate beside the sari-sari store", "address_text": "Purok 3, Daro"}, "cancel_reason": null, "cancelled_at": null, "created_at": "2026-10-26T03:14:00Z", "worker": null, "my_application": null, "applications_closed_reason": null, "reopen_count": 0, "proof_photos_required": true, "started_at": null, "proof_submitted_at": null, "auto_release_at": null, "completed_at": null, "completed_by": null, "work": null, "checkin": null, "chat_channel": null}}
     * @response 409 scenario="Key reused with other values" {"message": "This idempotency key was already used for a different operation.", "code": "IDEMPOTENCY_CONFLICT", "errors": {}}
     * @response 422 scenario="Invalid field" {"message": "The title field must be at least 5 characters.", "code": "VALIDATION_FAILED", "errors": {"title": ["The title field must be at least 5 characters."]}}
     * @response 422 scenario="Missing Idempotency-Key" {"message": "Send an Idempotency-Key header of 8 to 64 letters, digits, dashes or underscores.", "code": "VALIDATION_FAILED", "errors": {"idempotency_key": ["Send an Idempotency-Key header of 8 to 64 letters, digits, dashes or underscores."]}}
     * @response 403 {"message": "Complete your profile before posting a task.", "code": "TIER_TOO_LOW", "errors": {}}
     * @response 409 {"message": "You already have 5 open tasks.", "code": "LIMIT_REACHED", "errors": {"limit": "max_open_tasks_per_user", "max": 5}}
     * @response 409 scenario="Account review pending" {"message": "Your account is being reviewed. You can post again once the review is done.", "code": "ACCOUNT_REVIEW_PENDING", "errors": {"reason": "dormant_review"}}
     * @response 409 {"message": "Not enough points for this operation.", "code": "INSUFFICIENT_POINTS", "errors": {}}
     * @response 422 {"message": "Your account tier can offer up to 1,000 points.", "code": "POINTS_OVER_TIER_LIMIT", "errors": {"points": ["Your account tier can offer up to 1,000 points."], "max": 1000}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["description"]}}
     * @response 422 {"message": "That spot is outside the area we serve.", "code": "OUTSIDE_SERVICE_AREA", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreTaskRequest $request, TaskService $tasks): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        [$task, $created] = $tasks->create($user, $request->validated(), $request->idempotencyKey());

        return (new TaskResource($task))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Quote a task
     *
     * The fee the server will charge for an offer, what the worker would get,
     * your available points and the highest offer your tier allows (0 for
     * tier 0). Moves no points. Show it before posting. 60 per user per minute.
     *
     * @authenticated
     *
     * @queryParam points integer required The offer, a positive whole number. Example: 300
     *
     * @response 200 {"data": {"points": 300, "fee": 15, "worker_receives": 285, "available": 1200, "max_points": 1000}}
     * @response 422 {"message": "The points field is required.", "code": "VALIDATION_FAILED", "errors": {"points": ["The points field is required."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function quote(TaskQuoteRequest $request, TaskService $tasks): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return new JsonResponse(['data' => $tasks->quote($user, (int) $request->validated('points'))]);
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
     * @urlParam ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @queryParam lat number Your latitude, for distance_km. Never stored. Example: 9.3068
     * @queryParam lng number Your longitude, sent together with lat. Example: 123.3054
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "description": "Isang sedan, labas lang. May tubig at sabon dito.", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "fee": 15, "worker_receives": 285, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": 0.3, "deadline_at": "2026-10-28T09:00:00Z", "status": "open", "applicant_count": 0, "applications_open": true, "photos": [{"url": "http://localhost:8000/storage/tasks/01JBF6Q2M8R4T6V8X0Z2B4D6F8/k3J9xQ2mP7vR4tY8wZ1aB5cD6eF0gH2iJ4kL6mN8.jpg", "sort": 0}], "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "my_role": null, "created_at": "2026-10-26T03:14:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function show(ShowTaskRequest $request, Task $task): TaskResource
    {
        return new TaskResource($task, $request->origin());
    }

    /**
     * Cancel a task
     *
     * The poster cancels an open task (held included) and gets every locked
     * point back. An assigned task the worker has not started can be
     * cancelled alone from no_start_cancel_at (the deadline or 48 hours after
     * the pick, whichever comes first, but never sooner than 2 hours after
     * the pick): every point comes back, nobody's
     * standing changes, and the worker is told and loses the exact location.
     * Before that time the worker has to agree (409 CANCEL_NEEDS_AGREEMENT;
     * see the cancel request). A started task can't be cancelled here (409);
     * report a problem instead. Sending the cancel again after it went
     * through returns the cancelled task and changes nothing.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "description": "Isang sedan, labas lang. May tubig at sabon dito.", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "fee": 15, "worker_receives": 285, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": null, "deadline_at": "2026-10-28T09:00:00Z", "status": "cancelled", "moderation": "clean", "applicant_count": 0, "applications_open": false, "photos": [], "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "my_role": "poster", "location": {"lat": 9.3071, "lng": 123.3089, "landmark": "Blue gate beside the sari-sari store", "address_text": "Purok 3, Daro"}, "cancel_reason": "poster_cancelled", "cancelled_at": "2026-10-26T04:20:00Z", "created_at": "2026-10-26T03:14:00Z"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 scenario="Started" {"message": "Only an open task, or an assigned one the worker has not started, can be cancelled.", "code": "INVALID_TRANSITION", "errors": {"status": "in_progress"}}
     * @response 409 scenario="Too early after the pick" {"message": "The worker has to agree before this task can be cancelled.", "code": "CANCEL_NEEDS_AGREEMENT", "errors": {"no_start_at": "2026-11-07T07:00:00Z"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function cancel(Task $task, TaskService $tasks): TaskResource
    {
        Gate::authorize('cancel', $task);

        return new TaskResource($tasks->cancel($task));
    }

    /**
     * Drop out of a task
     *
     * The accepted worker gives the task back before starting. The task opens
     * again for the poster with the applicants who were not picked (at most
     * twice); the third dropout cancels the task and refunds the poster. You
     * can't apply to this task again. The reason is seen only by admins. A
     * retry answers 200 and changes nothing. 60 decisions per user per hour.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam reason string Why, at most 255 characters. Example: Nagkasakit po ako, pasensya na.
     *
     * @response 200 {"data": {"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "status": "released", "note": "Kaya ko po ito bukas ng umaga.", "earliest_start_at": "2026-10-29T01:00:00Z", "photos": [], "poster_questions": 0, "worker_questions": 0, "max_questions": 3, "task": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "points": 300, "deadline_at": "2026-10-31T09:00:00Z"}, "created_at": "2026-10-28T05:12:00Z", "decided_at": "2026-10-29T00:10:00Z"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "You can only drop out before the task starts.", "code": "INVALID_TRANSITION", "errors": {"status": "in_progress"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function withdraw(WithdrawFromTaskRequest $request, Task $task, TaskService $tasks): MyApplicationResource
    {
        /** @var User $worker */
        $worker = $request->user();
        $reason = $request->validated('reason');

        return new MyApplicationResource($tasks->releaseWorker($worker, $task, $reason === null ? null : (string) $reason));
    }

    /**
     * Start a task
     *
     * The picked worker starts the job. lat and lng (both or neither) check in:
     * the poster sees only how far from the pin you were, never the point, and
     * a check-in far from the pin or without a location is flagged but never
     * refused. Up to 4 before photos (limits.max_proof_photos) are kept
     * privately for the poster and you. Starting after the deadline is allowed.
     * Sending it again after it went through returns the task and keeps none of
     * the new photos. Start, proof and confirm share a budget of 30 per user per
     * hour.
     *
     * @group Work
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam lat number Your latitude, sent together with lng. Example: 9.3072
     * @bodyParam lng number Your longitude, sent together with lat. Example: 123.3090
     * @bodyParam before_photos file[] 0 to 4 JPEG, PNG or WebP images, 5 MB each.
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "in_progress", "my_role": "worker", "started_at": "2026-10-28T01:05:00Z", "proof_submitted_at": null, "auto_release_at": null, "completed_at": null, "completed_by": null, "proof_photos_required": true, "work": {"note": null, "before_photos": [{"url": "https://api.bayanihan.ph/api/v1/tasks/01JBF6Q2M8R4T6V8X0Z2B4D6F8/work-photos/before/0?expires=1761614700&signature=4f1c", "sort": 0}], "after_photos": []}, "chat_channel": "task.01JBF6Q2M8R4T6V8X0Z2B4D6F8.01JBG9W2X4Y6Z8A0B2C4D6E8F0"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "Only the picked worker can start an assigned task.", "code": "INVALID_TRANSITION", "errors": {"status": "proof_submitted"}}
     * @response 422 {"message": "The before photos field must not have more than 4 items.", "code": "VALIDATION_FAILED", "errors": {"before_photos": ["The before photos field must not have more than 4 items."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function start(StartTaskRequest $request, Task $task, TaskService $tasks): TaskResource
    {
        /** @var User $worker */
        $worker = $request->user();
        $origin = $request->origin();
        $checkin = $origin === null ? null : ['lat' => $origin->latitude, 'lng' => $origin->longitude];

        return new TaskResource($tasks->start($worker, $task, $checkin, $request->photos()));
    }

    /**
     * Report the work done
     *
     * The worker's "Report": the started task waits for the poster, and the
     * points release to the worker timers.auto_release_hours (24) later unless
     * the poster confirms sooner. When the poster asked for photos, 1 to 4
     * after photos are required; otherwise 0 to 4. The note is shown to the
     * poster with phone numbers, links and emails hidden. lat and lng (both or
     * neither) check in again like at the start. Sending it again after it went
     * through returns the task and keeps none of the new photos.
     *
     * @group Work
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam note string At most 300 characters. Example: Tapos na po, malinis na ang kotse.
     * @bodyParam lat number Your latitude, sent together with lng. Example: 9.3069
     * @bodyParam lng number Your longitude, sent together with lat. Example: 123.3087
     * @bodyParam photos file[] 1 to 4 (or 0 to 4 when not required) JPEG, PNG or WebP images, 5 MB each.
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "proof_submitted", "my_role": "worker", "started_at": "2026-10-28T01:05:00Z", "proof_submitted_at": "2026-10-28T03:00:00Z", "auto_release_at": "2026-10-29T03:00:00Z", "completed_at": null, "completed_by": null, "proof_photos_required": true, "work": {"note": "Tapos na po, malinis na ang kotse.", "before_photos": [], "after_photos": [{"url": "https://api.bayanihan.ph/api/v1/tasks/01JBF6Q2M8R4T6V8X0Z2B4D6F8/work-photos/after/0?expires=1761622200&signature=9b2e", "sort": 0}]}, "chat_channel": "task.01JBF6Q2M8R4T6V8X0Z2B4D6F8.01JBG9W2X4Y6Z8A0B2C4D6E8F0"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "Only the worker of a started task can report it done.", "code": "INVALID_TRANSITION", "errors": {"status": "assigned"}}
     * @response 422 {"message": "This task needs at least one photo of the finished work.", "code": "VALIDATION_FAILED", "errors": {"photos": ["This task needs at least one photo of the finished work."]}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["note"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function proof(SubmitProofRequest $request, Task $task, TaskService $tasks): TaskResource
    {
        /** @var User $worker */
        $worker = $request->user();
        $origin = $request->origin();
        $checkin = $origin === null ? null : ['lat' => $origin->latitude, 'lng' => $origin->longitude];

        return new TaskResource($tasks->submitProof($worker, $task, $request->note(), $checkin, $request->photos()));
    }

    /**
     * Confirm the work
     *
     * The poster agrees the reported work is done: the task completes and the
     * worker receives the points minus the fee. Without a confirm the points
     * release automatically at auto_release_at. A task that is already
     * completed, by you or by the automatic release, answers 200 as it is and
     * pays nothing more, so a retry is always safe; an Idempotency-Key header
     * is accepted but not needed. Only a task whose work was reported done can
     * be confirmed (409 otherwise).
     *
     * @group Work
     *
     * @authenticated
     *
     * @header Idempotency-Key 2c9d7e10-5a4b-4f3e-8d21-7b6a5c4d3e2f
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "completed", "my_role": "poster", "points": 300, "fee": 15, "worker_receives": 285, "started_at": "2026-10-28T01:05:00Z", "proof_submitted_at": "2026-10-28T03:00:00Z", "auto_release_at": "2026-10-29T03:00:00Z", "completed_at": "2026-10-28T04:10:00Z", "completed_by": "poster", "checkin": {"start_distance_m": 40, "proof_distance_m": 35, "flagged": false}, "chat_channel": "task.01JBF6Q2M8R4T6V8X0Z2B4D6F8.01JBG9W2X4Y6Z8A0B2C4D6E8F0"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "The task can be confirmed once the worker reports it done.", "code": "INVALID_TRANSITION", "errors": {"status": "in_progress"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function confirm(Request $request, Task $task, TaskService $tasks): TaskResource
    {
        Gate::authorize('confirm', $task);
        /** @var User $poster */
        $poster = $request->user();

        return new TaskResource($tasks->confirm($poster, $task));
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MyTaskListRequest;
use App\Http\Resources\V1\TaskCardResource;
use App\Models\Task;
use App\Models\User;
use App\Queries\MyTasksQuery;
use Illuminate\Http\JsonResponse;

/**
 * @group Me
 */
class MeTaskController extends Controller
{
    /**
     * List my posted tasks
     *
     * Every task I posted, newest first, in any status and moderation state
     * (held and hidden included), with status and moderation on each card.
     * status filters by group: open, active (assigned, in progress, proof
     * submitted or disputed), completed or cancelled.
     *
     * @authenticated
     *
     * @queryParam status string open, active, completed or cancelled. Example: open
     * @queryParam per_page integer 1 to 50, default 20. Example: 20
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": null, "deadline_at": "2026-10-28T09:00:00Z", "applicant_count": 0, "applications_open": true, "cover_photo_url": null, "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "is_mine": true, "created_at": "2026-10-26T03:14:00Z", "status": "open", "moderation": "clean"}], "meta": {"next_cursor": null, "per_page": 20}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function tasks(MyTaskListRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond($request, new MyTasksQuery($user, MyTasksQuery::POSTED, $request->statuses()), withModeration: true);
    }

    /**
     * List my jobs
     *
     * Tasks where I am the accepted worker, newest first, with status on each
     * card. Tasks I only applied to are not listed. status filters by group:
     * active, completed or cancelled.
     *
     * @authenticated
     *
     * @queryParam status string active, completed or cancelled. Example: active
     * @queryParam per_page integer 1 to 50, default 20. Example: 20
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "category": {"key": "car_wash", "label": "Car wash", "icon": "local_car_wash"}, "points": 300, "barangay": {"key": "daro", "name": "Daro"}, "approx_location": {"lat": 9.3088, "lng": 123.3070, "radius_m": 350}, "distance_km": null, "deadline_at": "2026-10-28T09:00:00Z", "applicant_count": 3, "applications_open": false, "cover_photo_url": null, "poster": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana R.", "photo_url": null, "verified": false, "rating_avg": "4.7", "rating_count": 9}, "is_mine": false, "created_at": "2026-10-26T03:14:00Z", "status": "assigned"}], "meta": {"next_cursor": null, "per_page": 20}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function jobs(MyTaskListRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond($request, new MyTasksQuery($user, MyTasksQuery::JOBS, $request->statuses()), withModeration: false);
    }

    private function respond(MyTaskListRequest $request, MyTasksQuery $list, bool $withModeration): JsonResponse
    {
        [$tasks, $next] = $list->page($request->perPage(), $request->cursor());

        return new JsonResponse([
            'data' => $tasks->map(fn (Task $task) => (new TaskCardResource($task, withStatus: true, withModeration: $withModeration))->resolve($request))->all(),
            'meta' => ['next_cursor' => $next, 'per_page' => $request->perPage()],
        ]);
    }
}

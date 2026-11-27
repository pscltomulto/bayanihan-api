<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MyApplicationListRequest;
use App\Http\Resources\V1\MyApplicationResource;
use App\Models\Application;
use App\Models\User;
use App\Queries\PageCursor;
use Illuminate\Http\JsonResponse;

/**
 * @group Applications
 */
class MeApplicationController extends Controller
{
    public const CURSOR_SCOPE = 'me.applications';

    /**
     * List my applications
     *
     * Every task I applied to, newest first, in my own view. status filters by
     * group: active (pending or accepted) or closed (not selected, withdrawn,
     * expired or released).
     *
     * @authenticated
     *
     * @queryParam status string active or closed. Example: active
     * @queryParam per_page integer 1 to 50, default 20. Example: 20
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"ulid": "01JBG2A7K3M5N7P9Q1R3S5T7V9", "status": "pending", "note": "Kaya ko po ito bukas ng umaga.", "earliest_start_at": "2026-10-29T01:00:00Z", "photos": [], "poster_questions": 0, "worker_questions": 0, "max_questions": 3, "task": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "points": 300, "deadline_at": "2026-10-31T09:00:00Z"}, "created_at": "2026-10-28T05:12:00Z", "decided_at": null}], "meta": {"next_cursor": null, "per_page": 20}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function index(MyApplicationListRequest $request): JsonResponse
    {
        /** @var User $worker */
        $worker = $request->user();
        $statuses = $request->statuses();

        $query = Application::query()
            ->where('applications.worker_id', $worker->id)
            ->whereHas('task')
            ->when($statuses !== null, fn ($q) => $q->whereIn('applications.status', $statuses))
            ->with(['task', 'photos']);

        [$applications, $next] = PageCursor::newestPage($query, $request->perPage(), $request->cursor(), self::CURSOR_SCOPE, $worker->id);

        return new JsonResponse([
            'data' => $applications->map(fn (Application $application) => (new MyApplicationResource($application))->resolve($request))->all(),
            'meta' => ['next_cursor' => $next, 'per_page' => $request->perPage()],
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\NotificationListRequest;
use App\Http\Requests\Api\V1\ReadNotificationsRequest;
use App\Http\Resources\V1\NotificationResource;
use App\Models\User;
use App\Queries\PageCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Notifications\DatabaseNotification;

/**
 * @group Notifications
 */
class MeNotificationController extends Controller
{
    public const CURSOR_SCOPE = 'me.notifications';

    /**
     * List my notifications
     *
     * Newest first. unread_count counts every unread notification, whatever
     * the filter. Rows older than 90 days are pruned.
     *
     * @authenticated
     *
     * @queryParam unread boolean Only unread notifications. Example: 1
     * @queryParam per_page integer 1 to 50, default 20. Example: 20
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"id": "9b1f3c0e-2a4d-4c55-9a1e-6d1f0c2b3a4e", "kind": "proof_submitted", "title": "Work reported done", "body": "Ben says the work is done. Points release to Ben on Nov 5, 3:00 PM unless you confirm sooner.", "task_ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": null, "standing": null, "read_at": null, "created_at": "2026-11-04T07:00:00Z"}], "meta": {"next_cursor": null, "per_page": 20, "unread_count": 1}}
     * @response 422 scenario="Bad cursor" {"message": "The cursor is not valid for this list.", "code": "VALIDATION_FAILED", "errors": {"cursor": ["The cursor is not valid for this list."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function index(NotificationListRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = $request->perPage();
        $cursor = $request->cursor();

        $query = $this->notificationsOf($user)
            ->when($request->unreadOnly(), fn (Builder $q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($cursor !== null) {
            [$createdAt, $id] = PageCursor::decode($cursor, self::CURSOR_SCOPE, $user->id, 2);
            $query->whereRaw('(notifications.created_at, notifications.id) < (?, ?)', [$createdAt, $id]);
        }

        [$rows, $next] = PageCursor::page($query, $perPage, self::CURSOR_SCOPE, $user->id,
            fn (DatabaseNotification $row) => [(string) $row->getRawOriginal('created_at'), (string) $row->id]);

        return new JsonResponse([
            'data' => $rows->map(fn (DatabaseNotification $row) => (new NotificationResource($row))->resolve($request))->all(),
            'meta' => ['next_cursor' => $next, 'per_page' => $perPage, 'unread_count' => $this->unreadCount($user)],
        ]);
    }

    /**
     * Mark notifications read
     *
     * Marks the given notifications, or every unread one when ids is left
     * out. Ids of other users' notifications are ignored. Safe to repeat.
     * 60 per user per minute.
     *
     * @authenticated
     *
     * @bodyParam ids string[] Up to 100 notification ids. Example: ["9b1f3c0e-2a4d-4c55-9a1e-6d1f0c2b3a4e"]
     *
     * @response 200 {"data": {"unread_count": 0}}
     * @response 422 {"message": "The ids.0 field must be a valid UUID.", "code": "VALIDATION_FAILED", "errors": {"ids.0": ["The ids.0 field must be a valid UUID."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function read(ReadNotificationsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ids = $request->ids();

        $this->notificationsOf($user)
            ->whereNull('read_at')
            ->when($ids !== null, fn (Builder $q) => $q->whereIn('id', $ids))
            ->update(['read_at' => now()]);

        return new JsonResponse(['data' => ['unread_count' => $this->unreadCount($user)]]);
    }

    /**
     * @return Builder<DatabaseNotification>
     */
    private function notificationsOf(User $user): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id);
    }

    private function unreadCount(User $user): int
    {
        return $this->notificationsOf($user)->whereNull('read_at')->count();
    }
}

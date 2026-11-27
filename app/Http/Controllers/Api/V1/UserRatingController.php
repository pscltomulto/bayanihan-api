<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UserRatingListRequest;
use App\Http\Resources\V1\PublicRatingResource;
use App\Models\Rating;
use App\Models\User;
use App\Queries\PageCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * @group Ratings
 */
class UserRatingController extends Controller
{
    public const CURSOR_SCOPE = 'users.ratings';

    /**
     * List a user's reviews
     *
     * The visible ratings a user received, newest first: stars, comment,
     * whether they were rated as poster or worker, and the rater's public
     * profile. A rating shows here once both sides rated or 7 days after the
     * task was completed. No task title or category is shown.
     *
     * @authenticated
     *
     * @urlParam ulid string required The user's ulid. Example: 01JB3X5V8Y2K4M6N8P0Q2R4S6T
     *
     * @queryParam per_page integer 1 to 50, default 20. Example: 20
     * @queryParam cursor string The next_cursor of the previous page. No-example
     *
     * @response 200 {"data": [{"ulid": "01jbh2k4m6n8p0q2r4s6t8v0w2", "stars": 5, "comment": "Salamat, ang limpyo!", "role_of_rated": "worker", "from": {"ulid": "01JB3X5V8Y2K4M6N8P0Q2R4S6T", "display_name": "Ana", "photo_url": null, "verified": false, "rating_avg": "4.0", "rating_count": 1}, "created_at": "2026-11-05T07:00:00Z"}], "meta": {"next_cursor": null, "per_page": 20}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 422 {"message": "The cursor is not valid for this list.", "code": "VALIDATION_FAILED", "errors": {"cursor": ["The cursor is not valid for this list."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function index(UserRatingListRequest $request, string $ulid): JsonResponse
    {
        $user = User::query()->visibleToPublic()->where('ulid', strtolower($ulid))->firstOrFail();
        /** @var User $viewer */
        $viewer = $request->user();
        $perPage = $request->perPage();
        $cursor = $request->cursor();

        $query = Rating::query()
            ->with(['fromUser' => fn ($query) => $query->withTrashed()->with('stats')])
            ->where('to_user_id', $user->id)
            ->where('visible', true)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($cursor !== null) {
            [$createdAt, $id] = PageCursor::decode($cursor, self::CURSOR_SCOPE, $viewer->id, 2);
            $query->where(fn (Builder $q) => $q->where('created_at', '<', $createdAt)
                ->orWhere(fn (Builder $q) => $q->where('created_at', $createdAt)->where('id', '<', (int) $id)));
        }

        [$ratings, $next] = PageCursor::page($query, $perPage, self::CURSOR_SCOPE, $viewer->id, fn (Rating $rating) => [(string) $rating->getRawOriginal('created_at'), (string) $rating->id]);

        return new JsonResponse([
            'data' => $ratings->map(fn (Rating $rating) => (new PublicRatingResource($rating))->toArray($request))->all(),
            'meta' => ['next_cursor' => $next, 'per_page' => $perPage],
        ]);
    }
}

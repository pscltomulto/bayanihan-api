<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreRatingRequest;
use App\Http\Resources\V1\RatingResource;
use App\Models\Task;
use App\Models\User;
use App\Services\RatingService;

/**
 * @group Ratings
 */
class TaskRatingController extends Controller
{
    /**
     * Rate the other side
     *
     * The poster rates the worker, or the worker rates the poster, once a
     * task is completed: 1 to 5 stars and an optional comment (contact
     * details are masked, blocked words refused). Rate within 14 days of the
     * completion. Your rating stays hidden (visible false) until the other
     * side rates too or 7 days have passed since the completion; only then
     * does it count in their average. The other side is reminded to rate,
     * without your stars. Sending the same rating again answers 200 with it;
     * a different one is refused (no edits).
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam stars integer required 1 to 5. Example: 5
     * @bodyParam comment string Up to 300 characters. Example: Salamat, ang limpyo!
     *
     * @response 201 {"data": {"ulid": "01jbh2k4m6n8p0q2r4s6t8v0w2", "stars": 5, "comment": "Salamat, ang limpyo!", "role_of_rated": "worker", "visible": false, "created_at": "2026-11-05T07:00:00Z"}}
     * @response 403 {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 scenario="Not completed" {"message": "Only a completed task can be rated.", "code": "INVALID_TRANSITION", "errors": {"status": "proof_submitted"}}
     * @response 409 scenario="Rated differently before" {"message": "You already rated this task.", "code": "ALREADY_RATED", "errors": {"rated_at": "2026-11-05T07:00:00Z"}}
     * @response 409 scenario="Window closed" {"message": "Rating for this task has closed.", "code": "RATING_CLOSED", "errors": {"rate_until": "2026-11-19T07:00:00Z"}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["comment"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreRatingRequest $request, Task $task, RatingService $ratings): RatingResource
    {
        /** @var User $user */
        $user = $request->user();

        return new RatingResource($ratings->rate($user, $task, $request->stars(), $request->comment()));
    }
}

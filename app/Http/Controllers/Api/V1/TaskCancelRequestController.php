<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\TaskResource;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @group Work
 *
 * Cancelling an assigned task by agreement (decision 0007 Q4).
 */
class TaskCancelRequestController extends Controller
{
    /**
     * Ask to cancel
     *
     * The poster or the worker of an assigned task (not started yet) asks to
     * cancel it. The other side is told and can accept or decline; you can
     * withdraw the request. If they accept, every point goes back to the
     * poster and the poster loses 10 standing, whoever asked. Starting the
     * task clears the request. Asking again answers 200 as it is; while the
     * other side's request is pending, accept theirs instead (409). After
     * your request is withdrawn or declined you can ask again only after 12
     * hours (409 with retry_at).
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "assigned", "my_role": "poster", "cancel_request": {"requested_by": "poster", "requested_at": "2026-11-05T07:00:00Z", "cooldown_until": null}, "no_start_cancel_at": "2026-11-07T05:00:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 scenario="Not assigned" {"message": "Only an assigned task the worker has not started can be cancelled by agreement.", "code": "INVALID_TRANSITION", "errors": {"status": "in_progress"}}
     * @response 409 scenario="The other side asked first" {"message": "The other side already asked to cancel; accept their request instead.", "code": "CANCEL_REQUEST_PENDING", "errors": {"requested_by": "worker"}}
     * @response 409 scenario="Asked again too soon" {"message": "Your last cancel request on this task was withdrawn or declined; you can ask again later.", "code": "CANCEL_REQUEST_COOLDOWN", "errors": {"retry_at": "2026-11-05T19:00:00Z"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(Request $request, Task $task, TaskService $tasks): TaskResource
    {
        Gate::authorize('cancelRequest', $task);
        /** @var User $user */
        $user = $request->user();

        return new TaskResource($tasks->requestCancel($user, $task));
    }

    /**
     * Accept a cancel request
     *
     * The side that did not ask agrees: the task is cancelled (cancel_reason
     * mutual), every point goes back to the poster, the poster loses 10
     * standing, and the worker loses the exact location. A repeat after the
     * mutual cancel answers the task and changes nothing. Accepting your own
     * request, or with nothing pending, answers 409.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @response 200 {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "cancelled", "my_role": "worker", "cancel_reason": "mutual", "cancelled_at": "2026-11-05T08:00:00Z", "cancel_request": null}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "There is no cancel request from the other side to accept.", "code": "INVALID_TRANSITION", "errors": {"status": "assigned"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function accept(Request $request, Task $task, TaskService $tasks): TaskResource
    {
        Gate::authorize('cancelRequest', $task);
        /** @var User $user */
        $user = $request->user();

        return new TaskResource($tasks->acceptCancel($user, $task));
    }

    /**
     * Withdraw or decline a cancel request
     *
     * The side that asked withdraws the request, or the other side declines
     * it; the task carries on. Nobody is notified; the chat shows a system
     * message. With nothing pending an assigned task is answered as it is;
     * any other status answers 409. The asker's side then shows
     * cancel_request.cooldown_until, the earliest time it can ask again; the
     * other side never sees it.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @response 200 scenario="Withdrawn by the asker" {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "assigned", "my_role": "worker", "cancel_request": {"requested_by": null, "requested_at": null, "cooldown_until": "2026-11-05T19:00:00Z"}}}
     * @response 200 scenario="Declined by the other side" {"data": {"ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "title": "Hugas ng kotse sa Rizal Boulevard", "status": "assigned", "my_role": "poster", "cancel_request": null}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "There is no cancel request to withdraw or decline.", "code": "INVALID_TRANSITION", "errors": {"status": "in_progress"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function destroy(Request $request, Task $task, TaskService $tasks): TaskResource
    {
        Gate::authorize('cancelRequest', $task);
        /** @var User $user */
        $user = $request->user();

        return new TaskResource($tasks->withdrawCancelRequest($user, $task));
    }
}

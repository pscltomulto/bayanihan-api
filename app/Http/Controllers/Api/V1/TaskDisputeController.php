<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDisputeRequest;
use App\Http\Resources\V1\DisputeResource;
use App\Models\Task;
use App\Models\User;
use App\Services\DisputeService;

/**
 * @group Disputes
 */
class TaskDisputeController extends Controller
{
    /**
     * Report a problem
     *
     * The poster disputes the work once a worker is picked: from assigned,
     * in_progress, or proof_submitted before auto_release_at. The task moves
     * to disputed, the automatic release stops (auto_release_at becomes null)
     * and the points stay on hold until Bayanihan decides. The worker is told
     * and has 24 hours to give their side; a decision is due within 72 hours.
     * Send multipart to attach up to 4 photos (JSON works without photos).
     * The statement is masked for contact details; blocked words are
     * refused. A second report by you answers 200 with the open dispute and
     * keeps none of the new photos.
     *
     * @authenticated
     *
     * @urlParam task_ulid string required The task ulid. Example: 01JBF6Q2M8R4T6V8X0Z2B4D6F8
     *
     * @bodyParam reason string required not_done, poor_quality, no_show, wrong_task, unsafe or other. Example: poor_quality
     * @bodyParam statement string required 10 to 1,000 characters. Example: Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.
     * @bodyParam photos file[] Up to 4 images (jpg, png, webp), 5 MB each. No-example
     *
     * @response 201 {"data": {"ulid": "01jbh3a1b2c3d4e5f6g7h8j9k0", "task_ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "poor_quality", "status": "awaiting_response", "opened_by": "poster", "statements": {"poster": "Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.", "worker": null}, "evidence": {"poster": [{"ulid": "01jbh3a5m6n7p8q9r0s1t2v3w4", "url": "https://api.example.com/api/v1/disputes/01jbh3a1b2c3d4e5f6g7h8j9k0/evidence/01jbh3a5m6n7p8q9r0s1t2v3w4?expires=1762330000&signature=…", "created_at": "2026-11-05T07:00:00Z"}], "worker": []}, "response_due_at": "2026-11-06T07:00:00Z", "decision_due_at": "2026-11-08T07:00:00Z", "outcome": null, "worker_share": null, "admin_note": null, "resolved_at": null, "created_at": "2026-11-05T07:00:00Z"}}
     * @response 403 scenario="The worker" {"message": "This action is unauthorized.", "code": "FORBIDDEN", "errors": {}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 scenario="Wrong status" {"message": "A problem can be reported once a worker is picked and until the task is complete.", "code": "INVALID_TRANSITION", "errors": {"status": "completed"}}
     * @response 409 scenario="Release time passed" {"message": "The points were already due for release; a problem can no longer be reported.", "code": "DISPUTE_WINDOW_CLOSED", "errors": {"auto_release_at": "2026-11-05T07:00:00Z"}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["statement"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function store(StoreDisputeRequest $request, Task $task, DisputeService $disputes): DisputeResource
    {
        /** @var User $poster */
        $poster = $request->user();

        return new DisputeResource($disputes->open($poster, $task, $request->reason(), $request->statement(), $request->photos()));
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\DisputeResource;
use App\Models\Dispute;
use Illuminate\Support\Facades\Gate;

/**
 * @group Disputes
 */
class DisputeController extends Controller
{
    /**
     * Show a dispute
     *
     * The task's poster and its current worker only. Both statements (contact
     * details masked) and both sides' photos, each behind a 30-minute signed
     * link. status is awaiting_response until the worker gives their side,
     * then open until Bayanihan decides (resolved, with outcome and
     * worker_share). A suspended party can still read it.
     *
     * @authenticated
     *
     * @urlParam dispute string required The dispute ulid. Example: 01jbh3a1b2c3d4e5f6g7h8j9k0
     *
     * @response 200 {"data": {"ulid": "01jbh3a1b2c3d4e5f6g7h8j9k0", "task_ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "poor_quality", "status": "open", "opened_by": "poster", "statements": {"poster": "Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.", "worker": "Nilinis ko po lahat, may mga litrato."}, "evidence": {"poster": [], "worker": [{"ulid": "01jbh3a5m6n7p8q9r0s1t2v3w4", "url": "https://api.example.com/api/v1/disputes/01jbh3a1b2c3d4e5f6g7h8j9k0/evidence/01jbh3a5m6n7p8q9r0s1t2v3w4?expires=1762330000&signature=…", "created_at": "2026-11-05T08:00:00Z"}]}, "response_due_at": "2026-11-06T07:00:00Z", "decision_due_at": "2026-11-08T07:00:00Z", "outcome": null, "worker_share": null, "admin_note": null, "resolved_at": null, "created_at": "2026-11-05T07:00:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     */
    public function show(Dispute $dispute): DisputeResource
    {
        Gate::authorize('view', $dispute);

        return new DisputeResource($dispute);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDisputeEvidenceRequest;
use App\Http\Requests\Api\V1\StoreDisputeStatementRequest;
use App\Http\Resources\V1\DisputeResource;
use App\Models\Dispute;
use App\Models\User;
use App\Services\DisputeService;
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
     * @urlParam ulid string required The dispute ulid. Example: 01jbh3a1b2c3d4e5f6g7h8j9k0
     *
     * @response 200 {"data": {"ulid": "01jbh3a1b2c3d4e5f6g7h8j9k0", "task_ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "poor_quality", "status": "open", "opened_by": "poster", "statements": {"poster": "Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.", "worker": "Nilinis ko po lahat, may mga litrato."}, "evidence": {"poster": [], "worker": [{"ulid": "01jbh3a5m6n7p8q9r0s1t2v3w4", "url": "https://api.example.com/api/v1/disputes/01jbh3a1b2c3d4e5f6g7h8j9k0/evidence/01jbh3a5m6n7p8q9r0s1t2v3w4?expires=1762330000&signature=…", "created_at": "2026-11-05T08:00:00Z"}]}, "response_due_at": "2026-11-06T07:00:00Z", "decision_due_at": "2026-11-08T07:00:00Z", "outcome": null, "worker_share": null, "admin_note": null, "resolved_at": null, "created_at": "2026-11-05T07:00:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function show(Dispute $dispute): DisputeResource
    {
        Gate::authorize('view', $dispute);

        return new DisputeResource($dispute);
    }

    /**
     * Give your side
     *
     * Each party gives one statement (the poster's is the one sent when
     * reporting the problem), 10 to 1,000 characters with contact details
     * masked, optionally with photos (multipart). Once the worker has given
     * theirs the dispute is open for Bayanihan to decide. A statement after
     * response_due_at is still accepted until the dispute is resolved.
     *
     * @authenticated
     *
     * @urlParam dispute_ulid string required The dispute ulid. Example: 01jbh3a1b2c3d4e5f6g7h8j9k0
     *
     * @bodyParam statement string required 10 to 1,000 characters. Example: Nilinis ko po lahat, may mga litrato.
     * @bodyParam photos file[] Up to 4 images per side in all (jpg, png, webp), 5 MB each. No-example
     *
     * @response 200 {"data": {"ulid": "01jbh3a1b2c3d4e5f6g7h8j9k0", "task_ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "poor_quality", "status": "open", "opened_by": "poster", "statements": {"poster": "Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.", "worker": "Nilinis ko po lahat, may mga litrato."}, "evidence": {"poster": [], "worker": [{"ulid": "01jbh3a5m6n7p8q9r0s1t2v3w4", "url": "https://api.example.com/api/v1/disputes/01jbh3a1b2c3d4e5f6g7h8j9k0/evidence/01jbh3a5m6n7p8q9r0s1t2v3w4?expires=1762330000&signature=…", "created_at": "2026-11-05T08:00:00Z"}]}, "response_due_at": "2026-11-06T07:00:00Z", "decision_due_at": "2026-11-08T07:00:00Z", "outcome": null, "worker_share": null, "admin_note": null, "resolved_at": null, "created_at": "2026-11-05T07:00:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 scenario="Already given" {"message": "You already gave your side of this dispute.", "code": "STATEMENT_ALREADY_GIVEN", "errors": {}}
     * @response 409 scenario="Resolved" {"message": "This dispute is already resolved.", "code": "DISPUTE_RESOLVED", "errors": {}}
     * @response 422 {"message": "This post contains words that are not allowed.", "code": "CONTENT_BLOCKED", "errors": {"fields": ["statement"]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function statement(StoreDisputeStatementRequest $request, Dispute $dispute, DisputeService $disputes): DisputeResource
    {
        /** @var User $user */
        $user = $request->user();

        return new DisputeResource($disputes->addStatement($user, $dispute, $request->statement(), $request->photos()));
    }

    /**
     * Add photos
     *
     * More photos from your side until the dispute is resolved, at most 4 per
     * side in all, counting the ones sent with the report or the statement.
     *
     * @authenticated
     *
     * @urlParam dispute_ulid string required The dispute ulid. Example: 01jbh3a1b2c3d4e5f6g7h8j9k0
     *
     * @bodyParam photos file[] required 1 to 4 images (jpg, png, webp), 5 MB each. No-example
     *
     * @response 200 {"data": {"ulid": "01jbh3a1b2c3d4e5f6g7h8j9k0", "task_ulid": "01JBF6Q2M8R4T6V8X0Z2B4D6F8", "reason": "poor_quality", "status": "open", "opened_by": "poster", "statements": {"poster": "Hindi malinis ang loob ng kotse, may mantsa pa sa upuan.", "worker": "Nilinis ko po lahat, may mga litrato."}, "evidence": {"poster": [], "worker": [{"ulid": "01jbh3a5m6n7p8q9r0s1t2v3w4", "url": "https://api.example.com/api/v1/disputes/01jbh3a1b2c3d4e5f6g7h8j9k0/evidence/01jbh3a5m6n7p8q9r0s1t2v3w4?expires=1762330000&signature=…", "created_at": "2026-11-05T08:00:00Z"}]}, "response_due_at": "2026-11-06T07:00:00Z", "decision_due_at": "2026-11-08T07:00:00Z", "outcome": null, "worker_share": null, "admin_note": null, "resolved_at": null, "created_at": "2026-11-05T07:00:00Z"}}
     * @response 404 {"message": "Resource not found.", "code": "NOT_FOUND", "errors": {}}
     * @response 409 {"message": "This dispute is already resolved.", "code": "DISPUTE_RESOLVED", "errors": {}}
     * @response 422 {"message": "Each side can add at most 4 photos; you have 4.", "code": "VALIDATION_FAILED", "errors": {"photos": ["Each side can add at most 4 photos; you have 4."]}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function evidence(StoreDisputeEvidenceRequest $request, Dispute $dispute, DisputeService $disputes): DisputeResource
    {
        /** @var User $user */
        $user = $request->user();

        return new DisputeResource($disputes->addEvidence($user, $dispute, $request->photos()));
    }
}

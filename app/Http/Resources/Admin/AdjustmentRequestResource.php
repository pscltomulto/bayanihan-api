<?php

namespace App\Http\Resources\Admin;

use App\Models\AdjustmentRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One adjustment request on the adjustments page: the user's display name
 * and available points, and staff by name only.
 *
 * @property AdjustmentRequest $resource
 */
class AdjustmentRequestResource extends JsonResource
{
    public function __construct(AdjustmentRequest $resource, private readonly bool $canApprove, private readonly bool $canReject)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;
        /** @var User $user */
        $user = $row->user;

        return [
            'ulid' => $row->ulid,
            'status' => $row->displayStatus()->value,
            'amount' => $row->amount,
            'reason' => $row->reason,
            'user' => ['ulid' => $user->ulid, 'display_name' => $user->display_name, 'available' => $user->wallet->available ?? 0],
            'requested_by' => $row->requester?->name,
            'own_request' => $row->requested_by === $request->user('admin')?->getAuthIdentifier(),
            'decided_by' => $row->decider?->name,
            'created_at' => $row->created_at?->toIso8601ZuluString(),
            'expires_at' => $row->expires_at->toIso8601ZuluString(),
            'decided_at' => $row->decided_at?->toIso8601ZuluString(),
            'can_approve' => $this->canApprove,
            'can_reject' => $this->canReject,
        ];
    }
}

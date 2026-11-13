<?php

namespace App\Http\Resources\Admin;

use App\Models\AdminUser;
use App\Models\Verification;
use App\Services\Admin\AdminGate;
use App\Services\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the ID queue. Addressed by the user's ulid (verifications have none).
 *
 * @property Verification $resource
 */
class VerificationQueueItemResource extends JsonResource
{
    public const TARGET_HOURS = 24;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $user = $this->resource->user;

        return [
            'ulid' => $user->ulid,
            'display_name' => $user->display_name,
            'barangay' => $user->barangay?->name,
            'id_type' => $this->resource->id_type->value,
            'joined_at' => $user->created_at?->toIso8601ZuluString(),
            'submitted_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'overdue' => (bool) $this->resource->created_at?->lt(now()->subHours(self::TARGET_HOURS)),
            'reverification' => VerificationService::isReverification($this->resource, $user),
            'dormant' => VerificationService::isDormantFirstCheck($this->resource, $user),
            'own_account' => app(AdminGate::class)->isSelf($staff, $this->resource),
        ];
    }
}

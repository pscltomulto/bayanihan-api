<?php

namespace App\Http\Resources\Admin;

use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\StandingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the users list: no legal name or birth date (those stay on the
 * user page).
 *
 * @property User $resource
 */
class UserListItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $standing = $this->resource->stats->standing ?? StandingService::MAX;

        return [
            'ulid' => $this->resource->ulid,
            'display_name' => $this->resource->display_name,
            'phone' => $this->resource->phone,
            'tier' => $this->resource->tier->value,
            'status' => $this->resource->status->value,
            'standing' => $standing,
            'standing_band' => StandingService::band($standing),
            'rating_avg' => $this->resource->stats?->rating_avg,
            'rating_count' => $this->resource->stats->rating_count ?? 0,
            'joined_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'own_account' => app(AdminGate::class)->isSelf($staff, $this->resource),
        ];
    }
}

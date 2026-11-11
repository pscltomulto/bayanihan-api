<?php

namespace App\Http\Resources\Admin;

use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A staff member on the owner's staff pages: never the password hash, the
 * 2FA secret or recovery codes, only whether they are set up.
 *
 * @property AdminUser $resource
 */
class StaffMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $linked = $this->resource->linkedUser;

        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            'role' => $this->resource->role->value,
            'active' => $this->resource->active,
            'two_factor_confirmed' => $this->resource->hasConfirmedTwoFactor(),
            'password_change_pending' => $this->resource->password_changed_at === null,
            'linked_user' => $linked === null ? null : ['ulid' => $linked->ulid, 'display_name' => $linked->display_name],
            'last_login_at' => $this->resource->last_login_at?->toIso8601ZuluString(),
            'created_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'is_self' => $this->resource->id === $request->user('admin')?->getAuthIdentifier(),
        ];
    }
}

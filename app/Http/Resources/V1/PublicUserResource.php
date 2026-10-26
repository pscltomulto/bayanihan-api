<?php

namespace App\Http\Resources\V1;

use App\Enums\Tier;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * What any signed-in user may see about another user. An allowlist: never the
 * phone, legal name, birth date, status, tier number, suspension reason,
 * last_active_at, ID data or internal ids (golden rule 7, CLAUDE.md "Don't").
 *
 * @property User $resource
 */
class PublicUserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource->loadMissing(['barangay', 'stats']);

        return [
            'ulid' => $user->ulid,
            'display_name' => $user->display_name,
            'photo_url' => $user->photo_path === null ? null : Storage::disk('public')->url($user->photo_path),
            'bio' => $user->bio,
            'barangay' => $user->barangay === null ? null : ['key' => $user->barangay->key, 'name' => $user->barangay->name],
            'verified' => $user->tier === Tier::IdVerified,
            'rating_avg' => $user->stats->rating_avg ?? '0.0',
            'rating_count' => $user->stats->rating_count ?? 0,
            'tasks_done' => $user->stats->tasks_done ?? 0,
            'tasks_posted' => $user->stats->tasks_posted ?? 0,
            'member_since' => $user->created_at?->toIso8601ZuluString(),
        ];
    }
}

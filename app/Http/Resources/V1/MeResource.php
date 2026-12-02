<?php

namespace App\Http\Resources\V1;

use App\Enums\ConsentKind;
use App\Models\Category;
use App\Models\User;
use App\Services\ConsentService;
use App\Services\StandingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * The signed-in user's own profile. Never includes legal_name, birth_date,
 * ID image paths or internal ids.
 *
 * @property User $resource
 */
class MeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource->loadMissing(['barangay', 'skills', 'latestVerification', 'stats']);
        $missing = $user->missingProfileFields();
        $postBlockedReason = $user->postBlockedReason();
        $acceptedAt = app(ConsentService::class)->latestTermsAcceptance($user);

        return [
            'ulid' => $user->ulid,
            'phone' => $user->phone,
            'display_name' => $user->display_name,
            'photo_url' => $user->photo_path === null ? null : Storage::disk('public')->url($user->photo_path),
            'bio' => $user->bio,
            'language' => $user->language->value,
            'barangay' => $user->barangay === null ? null : ['key' => $user->barangay->key, 'name' => $user->barangay->name],
            'tier' => $user->tier->value,
            'status' => $user->status->value,
            'suspended_reason' => $user->suspended_reason,
            'profile_complete' => $missing === [],
            'missing' => $missing,
            'skills' => $user->skills
                ->sortBy([['sort', 'asc'], ['key', 'asc']])
                ->map(fn (Category $category) => (new SkillResource($category, $user->language))->resolve($request))
                ->values()
                ->all(),
            'reverify_required' => $user->reverify_required_at !== null,
            'can_post' => $postBlockedReason === null,
            'post_blocked_reason' => $postBlockedReason,
            'verification' => $user->latestVerification === null ? null : ['status' => $user->latestVerification->status->value],
            'stats' => [
                'rating_avg' => $user->stats->rating_avg ?? '0.0',
                'rating_count' => $user->stats->rating_count ?? 0,
                'tasks_done' => $user->stats->tasks_done ?? 0,
                'tasks_posted' => $user->stats->tasks_posted ?? 0,
                'standing' => $user->stats->standing ?? StandingService::MAX,
            ],
            'consent' => [
                'required' => $acceptedAt === null,
                'terms_version' => ConsentService::version(ConsentKind::Terms),
                'privacy_version' => ConsentService::version(ConsentKind::Privacy),
                'accepted_at' => $acceptedAt?->toIso8601ZuluString(),
            ],
            'created_at' => $user->created_at?->toIso8601ZuluString(),
        ];
    }
}

<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use App\Services\StandingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * The user page's profile block, private fields included (staff only).
 * flagged_messages is set by the controller (Q15).
 *
 * @property User $resource
 */
class UserProfileResource extends JsonResource
{
    public function __construct(User $resource, private readonly int $flaggedMessages)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource;
        $stats = $user->stats;
        $standing = $stats->standing ?? StandingService::MAX;

        return [
            'ulid' => $user->ulid,
            'display_name' => $user->display_name,
            'photo_url' => $user->photo_path === null ? null : Storage::disk('public')->url($user->photo_path),
            'phone' => $user->phone,
            'legal_name' => $user->legal_name,
            'birth_date' => $user->birth_date?->format('Y-m-d'),
            'barangay' => $user->barangay?->name,
            'language' => $user->language->value,
            'tier' => $user->tier->value,
            'status' => $user->status->value,
            'suspended_reason' => $user->suspended_reason,
            'deleted' => $user->deleted_at !== null,
            'standing' => $standing,
            'standing_band' => StandingService::band($standing),
            'rating_avg' => $stats?->rating_avg,
            'rating_count' => $stats->rating_count ?? 0,
            'counters' => [
                'tasks_done' => $stats->tasks_done ?? 0,
                'tasks_posted' => $stats->tasks_posted ?? 0,
                'tasks_cancelled' => $stats->tasks_cancelled ?? 0,
                'dropouts' => $stats->dropouts ?? 0,
                'disputes_opened' => $stats->disputes_opened ?? 0,
                'disputes_lost' => $stats->disputes_lost ?? 0,
                'reports_received' => $stats->reports_received ?? 0,
            ],
            'flagged_messages' => $this->flaggedMessages,
            'joined_at' => $user->created_at?->toIso8601ZuluString(),
            'last_active_at' => $user->last_active_at?->toIso8601ZuluString(),
        ];
    }
}

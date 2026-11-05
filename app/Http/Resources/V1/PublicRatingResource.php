<?php

namespace App\Http\Resources\V1;

use App\Http\Resources\V1\Concerns\TaskBlocks;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A visible rating on a profile: the rater's public block, never the task
 * (decision 0007 Q14).
 *
 * @property Rating $resource
 */
class PublicRatingResource extends JsonResource
{
    use TaskBlocks;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rating = $this->resource;
        /** @var User $from */
        $from = $rating->fromUser;

        return [
            'ulid' => $rating->ulid,
            'stars' => $rating->stars,
            'comment' => $rating->comment,
            'role_of_rated' => $rating->role_of_rated->value,
            'from' => $this->userBlock($from),
            'created_at' => $rating->created_at->toIso8601ZuluString(),
        ];
    }
}

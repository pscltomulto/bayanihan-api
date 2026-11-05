<?php

namespace App\Http\Resources\V1;

use App\Models\Rating;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The caller's own rating: who gave it is the caller, so no rater block.
 *
 * @property Rating $resource
 */
class RatingResource extends JsonResource
{
    /**
     * @return array{ulid: string, stars: int, comment: string|null, role_of_rated: string, visible: bool, created_at: string}
     */
    public function toArray(?Request $request = null): array
    {
        $rating = $this->resource;

        return [
            'ulid' => $rating->ulid,
            'stars' => $rating->stars,
            'comment' => $rating->comment,
            'role_of_rated' => $rating->role_of_rated->value,
            'visible' => $rating->visible,
            'created_at' => $rating->created_at->toIso8601ZuluString(),
        ];
    }
}

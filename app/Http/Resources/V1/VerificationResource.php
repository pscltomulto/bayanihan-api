<?php

namespace App\Http\Resources\V1;

use App\Models\Verification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The status of an ID check, for its owner. Image paths never leave the server.
 *
 * @property Verification $resource
 */
class VerificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->resource->status->value,
            'submitted_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'reject_reason' => $this->resource->reject_reason?->value,
            'reviewed_at' => $this->resource->reviewed_at?->toIso8601ZuluString(),
        ];
    }
}

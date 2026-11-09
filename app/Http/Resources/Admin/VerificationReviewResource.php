<?php

namespace App\Http\Resources\Admin;

use App\Models\Verification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The verification under review. Images are linked through the console's
 * streaming route, never by path or signed URL, and not at all once purged
 * or when the reviewer may not see them.
 *
 * @property Verification $resource
 */
class VerificationReviewResource extends JsonResource
{
    public function __construct(Verification $resource, private readonly bool $showImages)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = '/admin/verifications/'.$this->resource->user->ulid.'/images/';
        $purged = $this->resource->images_purged_at !== null;

        return [
            'id' => $this->resource->id,
            'status' => $this->resource->status->value,
            'id_type' => $this->resource->id_type->value,
            'reject_reason' => $this->resource->reject_reason?->value,
            'submitted_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'reviewed_at' => $this->resource->reviewed_at?->toIso8601ZuluString(),
            'images_purged' => $purged,
            'id_image_url' => $this->showImages && ! $purged ? $base.'id' : null,
            'selfie_url' => $this->showImages && ! $purged ? $base.'selfie' : null,
        ];
    }
}

<?php

namespace App\Http\Resources\V1;

use App\Models\ApplicationPhoto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * @property ApplicationPhoto $resource
 */
class ApplicationPhotoResource extends JsonResource
{
    public const URL_MINUTES = 30;

    /**
     * @return array{url: string, sort: int}
     */
    public function toArray(Request $request): array
    {
        return [
            'url' => URL::temporarySignedRoute('api.v1.applications.photos.show', now()->addMinutes(self::URL_MINUTES), [
                'application' => $this->resource->application->ulid,
                'sort' => $this->resource->sort,
            ]),
            'sort' => $this->resource->sort,
        ];
    }
}

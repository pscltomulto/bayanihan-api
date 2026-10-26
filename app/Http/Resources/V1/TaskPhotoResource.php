<?php

namespace App\Http\Resources\V1;

use App\Models\TaskPhoto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @property TaskPhoto $resource
 */
class TaskPhotoResource extends JsonResource
{
    /**
     * @return array{url: string, sort: int}
     */
    public function toArray(Request $request): array
    {
        return [
            'url' => Storage::disk('public')->url($this->resource->path),
            'sort' => $this->resource->sort,
        ];
    }
}

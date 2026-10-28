<?php

namespace App\Http\Resources\V1;

use App\Models\ApplicationMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ApplicationMessage $resource
 */
class ApplicationMessageResource extends JsonResource
{
    /**
     * @return array{from: string, body: string, created_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'from' => $this->resource->sender_id === $this->resource->application->worker_id ? 'worker' : 'poster',
            'body' => $this->resource->body,
            'created_at' => $this->resource->created_at->toIso8601ZuluString(),
        ];
    }
}

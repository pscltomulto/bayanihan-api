<?php

namespace App\Http\Resources\V1;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A registered push device. The fcm_token is never sent back.
 *
 * @property Device $resource
 */
class DeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'platform' => $this->resource->platform->value,
            'app_version' => $this->resource->app_version,
            'last_seen_at' => $this->resource->last_seen_at->toIso8601ZuluString(),
        ];
    }
}

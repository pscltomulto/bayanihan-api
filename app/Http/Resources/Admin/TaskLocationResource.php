<?php

namespace App\Http\Resources\Admin;

use App\Models\TaskLocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The exact pin and landmark, for the console's task page only. The typed
 * address stays on the server.
 *
 * @property TaskLocation $resource
 */
class TaskLocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'lat' => $this->resource->location->latitude,
            'lng' => $this->resource->location->longitude,
            'landmark' => $this->resource->landmark,
            'start_distance_m' => $this->resource->start_distance_m,
            'proof_distance_m' => $this->resource->proof_distance_m,
        ];
    }
}

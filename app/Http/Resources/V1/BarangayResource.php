<?php

namespace App\Http\Resources\V1;

use App\Models\Barangay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Barangay $resource
 */
class BarangayResource extends JsonResource
{
    /**
     * @return array{key: string, name: string}
     */
    public function toArray(Request $request): array
    {
        return ['key' => $this->resource->key, 'name' => $this->resource->name];
    }
}

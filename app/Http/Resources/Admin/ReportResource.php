<?php

namespace App\Http\Resources\Admin;

use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One report on the report page. details is the reporter's raw text; the
 * page renders it as text only.
 *
 * @property Report $resource
 */
class ReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reason' => $this->resource->reason->value,
            'reporter_tier' => $this->resource->reporter?->tier->value,
            'details' => $this->resource->details,
            'status' => $this->resource->status->value,
            'action_taken' => $this->resource->action_taken?->value,
            'created_at' => $this->resource->created_at?->toIso8601ZuluString(),
            'reviewed_at' => $this->resource->reviewed_at?->toIso8601ZuluString(),
        ];
    }
}

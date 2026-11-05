<?php

namespace App\Http\Resources\V1;

use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The reporter's echo: never the details, the reporter or the reported user.
 *
 * @property Report $resource
 */
class ReportResource extends JsonResource
{
    /**
     * @return array{type: string, target: string, reason: string, status: string, created_at: string|null}
     */
    public function toArray(?Request $request = null): array
    {
        $report = $this->resource;

        return [
            'type' => $report->reportable_type,
            'target' => (string) $report->reportable?->getAttribute('ulid'),
            'reason' => $report->reason->value,
            'status' => $report->status->value,
            'created_at' => $report->created_at?->toIso8601ZuluString(),
        ];
    }
}

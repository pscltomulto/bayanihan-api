<?php

namespace App\Http\Resources\V1;

use App\Http\Resources\V1\Concerns\TaskBlocks;
use App\Models\Application;
use App\Support\DistanceBand;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The poster's view of an application. match_score only orders the list and
 * the exact distance only picks the band; neither leaves the server (decision
 * 0005 #5, owner 2026-10-29).
 *
 * @property Application $resource
 */
class ApplicantResource extends JsonResource
{
    use TaskBlocks;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $application = $this->resource;
        $worker = $application->worker?->loadMissing('stats');

        return [
            'ulid' => $application->ulid,
            'status' => $application->status->value,
            'note' => $application->note,
            'earliest_start_at' => $application->earliest_start_at->toIso8601ZuluString(),
            'distance_band' => DistanceBand::of($application->distance_m),
            'category_done' => $application->category_done,
            'shortlisted' => $application->shortlisted,
            'photos' => ApplicationPhotoResource::collection($application->photos),
            'poster_questions' => $application->poster_questions,
            'worker_questions' => $application->worker_questions,
            'max_questions' => (int) Settings::get('limits.max_questions'),
            'worker' => $worker === null ? null : $this->userBlock($worker) + ['tasks_done' => $worker->stats->tasks_done ?? 0],
            'created_at' => $application->created_at?->toIso8601ZuluString(),
            'decided_at' => $application->decided_at?->toIso8601ZuluString(),
        ];
    }
}

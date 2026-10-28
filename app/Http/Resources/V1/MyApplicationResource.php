<?php

namespace App\Http\Resources\V1;

use App\Models\Application;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The worker's own view of an application: no distance, match score or star (decision 0005 #5).
 *
 * @property Application $resource
 */
class MyApplicationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $application = $this->resource;
        $task = $application->task;

        return [
            'ulid' => $application->ulid,
            'status' => $application->status->value,
            'note' => $application->note,
            'earliest_start_at' => $application->earliest_start_at->toIso8601ZuluString(),
            'photos' => ApplicationPhotoResource::collection($application->photos),
            'poster_questions' => $application->poster_questions,
            'worker_questions' => $application->worker_questions,
            'max_questions' => (int) Settings::get('limits.max_questions'),
            'task' => [
                'ulid' => $task->ulid,
                'title' => $task->title,
                'points' => $task->points,
                'deadline_at' => $task->deadline_at->toIso8601ZuluString(),
            ],
            'created_at' => $application->created_at?->toIso8601ZuluString(),
            'decided_at' => $application->decided_at?->toIso8601ZuluString(),
        ];
    }
}

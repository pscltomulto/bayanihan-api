<?php

namespace App\Http\Resources\V1;

use App\Enums\TaskPhotoKind;
use App\Http\Resources\V1\Concerns\TaskBlocks;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The task detail. The exact pin (location) goes only to viewers allowed by
 * TaskPolicy::viewExactLocation (golden rule 7); moderation and the cancel
 * fields only to the poster. distance_km is measured to approx_location from
 * $origin, when given.
 *
 * @property Task $resource
 */
class TaskResource extends JsonResource
{
    use TaskBlocks;

    public function __construct(Task $task, private readonly ?Point $origin = null)
    {
        parent::__construct($task);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource->loadMissing(['category', 'barangay', 'poster.stats']);
        /** @var User|null $viewer */
        $viewer = $request->user();
        $isPoster = $viewer !== null && $viewer->id === $task->poster_id;
        $isWorker = $viewer !== null && $task->worker_id !== null && $viewer->id === $task->worker_id;

        return [
            'ulid' => $task->ulid,
            'title' => $task->title,
            'description' => $task->description,
            'category' => $this->categoryBlock($task),
            'points' => $task->points,
            'fee' => $task->fee,
            'worker_receives' => $task->points - $task->fee,
            'barangay' => $this->barangayBlock($task),
            'approx_location' => $this->approxBlock($task),
            'distance_km' => $this->distanceKm($task, $this->origin),
            'deadline_at' => $task->deadline_at->toIso8601ZuluString(),
            'status' => $task->status->value,
            'moderation' => $this->when($isPoster, fn () => $task->moderation->value),
            'applicant_count' => $task->applicant_count,
            'applications_open' => $task->applications_open,
            'photos' => TaskPhotoResource::collection($task->photos()->where('kind', TaskPhotoKind::Task)->orderBy('sort')->get())->resolve($request),
            'poster' => $this->posterBlock($task),
            'my_role' => $isPoster ? 'poster' : ($isWorker ? 'worker' : null),
            'location' => $this->when($viewer?->can('viewExactLocation', $task) ?? false, function () use ($task) {
                $location = $task->location ?? $task->location()->firstOrFail();

                return [
                    'lat' => $location->location->latitude,
                    'lng' => $location->location->longitude,
                    'landmark' => $location->landmark,
                    'address_text' => $location->address_text,
                ];
            }),
            'cancel_reason' => $this->when($isPoster, fn () => $task->cancel_reason?->value),
            'cancelled_at' => $this->when($isPoster, fn () => $task->cancelled_at?->toIso8601ZuluString()),
            'created_at' => $task->created_at?->toIso8601ZuluString(),
        ];
    }
}

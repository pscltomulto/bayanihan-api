<?php

namespace App\Http\Resources\V1;

use App\Enums\TaskPhotoKind;
use App\Enums\Tier;
use App\Models\Task;
use App\Models\User;
use App\Support\Geo;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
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
        $poster = $task->poster;

        return [
            'ulid' => $task->ulid,
            'title' => $task->title,
            'description' => $task->description,
            'category' => ['key' => $task->category->key, 'label' => $task->category->label_en, 'icon' => $task->category->icon],
            'points' => $task->points,
            'fee' => $task->fee,
            'worker_receives' => $task->points - $task->fee,
            'barangay' => ['key' => $task->barangay->key, 'name' => $task->barangay->name],
            'approx_location' => [
                'lat' => round($task->approx_location->latitude, 5),
                'lng' => round($task->approx_location->longitude, 5),
                'radius_m' => (int) Settings::get('location.approx_offset_max_m'),
            ],
            'distance_km' => $this->origin === null ? null : Geo::km((int) round(Geo::distance($this->origin, $task->approx_location))),
            'deadline_at' => $task->deadline_at->toIso8601ZuluString(),
            'status' => $task->status->value,
            'moderation' => $this->when($isPoster, fn () => $task->moderation->value),
            'applicant_count' => $task->applicant_count,
            'applications_open' => $task->applications_open,
            'photos' => TaskPhotoResource::collection($task->photos()->where('kind', TaskPhotoKind::Task)->orderBy('sort')->get())->resolve($request),
            'poster' => [
                'ulid' => $poster->ulid,
                'display_name' => $poster->display_name,
                'photo_url' => $poster->photo_path === null ? null : Storage::disk('public')->url($poster->photo_path),
                'verified' => $poster->tier === Tier::IdVerified,
                'rating_avg' => $poster->stats->rating_avg ?? '0.0',
                'rating_count' => $poster->stats->rating_count ?? 0,
            ],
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

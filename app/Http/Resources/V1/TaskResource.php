<?php

namespace App\Http\Resources\V1;

use App\Enums\TaskPhotoKind;
use App\Enums\Tier;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * The task detail. The exact pin (location), moderation and the cancel fields
 * go to the poster only (golden rule 7); everyone else gets approx_location.
 *
 * @property Task $resource
 */
class TaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource->loadMissing(['category', 'barangay', 'poster.stats']);
        $isPoster = $request->user()?->getAuthIdentifier() === $task->poster_id;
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
            'distance_km' => null,
            'deadline_at' => $task->deadline_at->toIso8601ZuluString(),
            'status' => $task->status->value,
            'moderation' => $this->when($isPoster, fn () => $task->moderation->value),
            'applicant_count' => $task->applicant_count,
            'applications_open' => $task->applications_open,
            'photos' => $task->photos()->where('kind', TaskPhotoKind::Task)->orderBy('sort')->get()
                ->map(fn (TaskPhoto $photo) => ['url' => Storage::disk('public')->url($photo->path), 'sort' => $photo->sort])
                ->all(),
            'poster' => [
                'ulid' => $poster->ulid,
                'display_name' => $poster->display_name,
                'photo_url' => $poster->photo_path === null ? null : Storage::disk('public')->url($poster->photo_path),
                'verified' => $poster->tier === Tier::IdVerified,
                'rating_avg' => $poster->stats->rating_avg ?? '0.0',
                'rating_count' => $poster->stats->rating_count ?? 0,
            ],
            'my_role' => $isPoster ? 'poster' : null,
            'location' => $this->when($isPoster, function () use ($task) {
                $location = $task->location()->firstOrFail();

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

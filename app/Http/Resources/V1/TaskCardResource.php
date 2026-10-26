<?php

namespace App\Http\Resources\V1;

use App\Enums\TaskPhotoKind;
use App\Http\Resources\V1\Concerns\TaskBlocks;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Support\Geo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * A task in a list (feed, my tasks, my jobs). An allowlist: never the exact
 * pin, landmark, address, create_key or internal ids; moderation only in the
 * poster's own list. distance_km
 * comes from the feed query's distance_m (null without a location).
 *
 * @property Task $resource
 */
class TaskCardResource extends JsonResource
{
    use TaskBlocks;

    /**
     * @param  bool  $withStatus  for the viewer's own lists (/me/tasks, /me/jobs)
     * @param  bool  $withModeration  for the poster's own list only
     */
    public function __construct(Task $task, private readonly bool $withStatus = false, private readonly bool $withModeration = false)
    {
        parent::__construct($task);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource;
        $distance = $task->getAttribute('distance_m');
        /** @var TaskPhoto|null $cover */
        $cover = $task->photos->where('kind', TaskPhotoKind::Task)->sortBy('sort')->first();

        return [
            'ulid' => $task->ulid,
            'title' => $task->title,
            'category' => $this->categoryBlock($task),
            'points' => $task->points,
            'barangay' => $this->barangayBlock($task),
            'approx_location' => $this->approxBlock($task),
            'distance_km' => $distance === null ? null : Geo::km((int) round((float) $distance)),
            'deadline_at' => $task->deadline_at->toIso8601ZuluString(),
            'applicant_count' => $task->applicant_count,
            'applications_open' => $task->applications_open,
            'cover_photo_url' => $cover === null ? null : Storage::disk('public')->url($cover->path),
            'poster' => $this->posterBlock($task),
            'is_mine' => $request->user()?->getAuthIdentifier() === $task->poster_id,
            'created_at' => $task->created_at?->toIso8601ZuluString(),
            'status' => $this->when($this->withStatus, fn () => $task->status->value),
            'moderation' => $this->when($this->withModeration, fn () => $task->moderation->value),
        ];
    }
}

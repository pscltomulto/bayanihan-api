<?php

namespace App\Http\Resources\V1;

use App\Enums\TaskPhotoKind;
use App\Events\ChatMessageSent;
use App\Http\Resources\V1\Concerns\TaskBlocks;
use App\Models\Application;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\TaskPhoto;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The task detail. The exact pin (location) goes only to viewers allowed by
 * TaskPolicy::viewExactLocation (golden rule 7); moderation, the cancel
 * fields and the applications bookkeeping only to the poster. worker is the
 * picked worker for the poster and that worker; my_application is the
 * viewer's own application, never the poster's. chat_channel is the
 * current pairing's broadcast channel, for the same two. distance_km is measured to
 * approx_location from $origin, when given.
 *
 * @property Task $resource
 */
class TaskResource extends JsonResource
{
    use TaskBlocks;

    public const WORK_PHOTO_URL_MINUTES = 30;

    public function __construct(Task $task, private readonly ?Point $origin = null)
    {
        parent::__construct($task);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource->loadMissing(['category', 'barangay', 'poster.stats', 'taskPhotos']);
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
            'photos' => TaskPhotoResource::collection($task->taskPhotos)->resolve($request),
            'poster' => $this->posterBlock($task),
            'my_role' => $isPoster ? 'poster' : ($isWorker ? 'worker' : null),
            'worker' => ($isPoster || $isWorker) && $task->worker !== null ? $this->userBlock($task->worker->loadMissing('stats')) : null,
            'my_application' => $viewer === null || $isPoster ? null : $this->myApplication($task, $viewer),
            'applications_closed_reason' => $this->when($isPoster, fn () => $task->applications_closed_reason?->value),
            'reopen_count' => $this->when($isPoster, fn () => $task->reopen_count),
            'location' => $this->when($viewer?->can('viewExactLocation', $task) ?? false, function () use ($task) {
                /** @var TaskLocation $location */
                $location = $task->location;

                return [
                    'lat' => $location->location->latitude,
                    'lng' => $location->location->longitude,
                    'landmark' => $location->landmark,
                    'address_text' => $location->address_text,
                ];
            }),
            'cancel_reason' => $this->when($isPoster, fn () => $task->cancel_reason?->value),
            'cancelled_at' => $this->when($isPoster, fn () => $task->cancelled_at?->toIso8601ZuluString()),
            'proof_photos_required' => $task->proof_photos_required,
            'started_at' => $task->started_at?->toIso8601ZuluString(),
            'proof_submitted_at' => $task->proof_submitted_at?->toIso8601ZuluString(),
            'auto_release_at' => $task->auto_release_at?->toIso8601ZuluString(),
            'completed_at' => $task->completed_at?->toIso8601ZuluString(),
            'completed_by' => $task->completed_by?->value,
            'work' => $isPoster || $isWorker ? $this->workBlock($task) : null,
            'chat_channel' => ($isPoster || $isWorker) && $task->worker_id !== null ? ChatMessageSent::channelName($task->ulid, $task->worker->ulid ?? User::withTrashed()->whereKey($task->worker_id)->value('ulid')) : null,
            'checkin' => $this->when($isPoster, fn () => [
                'start_distance_m' => $task->location?->start_distance_m,
                'proof_distance_m' => $task->location?->proof_distance_m,
                'flagged' => $task->checkin_flag,
            ]),
            'created_at' => $task->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * The worker's report: the masked proof note and the before and after
     * photos, each behind a 30-minute signed URL.
     *
     * @return array{note: string|null, before_photos: list<array{url: string, sort: int}>, after_photos: list<array{url: string, sort: int}>}
     */
    private function workBlock(Task $task): array
    {
        $photos = $task->loadMissing('photos')->photos->sortBy('sort');
        $urls = fn (TaskPhotoKind $kind, string $segment) => $photos->where('kind', $kind)->map(fn (TaskPhoto $photo) => [
            'url' => URL::temporarySignedRoute(
                'api.v1.tasks.work-photos.show',
                now()->addMinutes(self::WORK_PHOTO_URL_MINUTES),
                ['task' => $task->ulid, 'kind' => $segment, 'sort' => $photo->sort],
            ),
            'sort' => $photo->sort,
        ])->values()->all();

        return [
            'note' => $task->proof_note,
            'before_photos' => $urls(TaskPhotoKind::Before, 'before'),
            'after_photos' => $urls(TaskPhotoKind::Proof, 'after'),
        ];
    }

    /**
     * @return array{ulid: string, status: string}|null
     */
    private function myApplication(Task $task, User $viewer): ?array
    {
        $application = Application::query()->where('task_id', $task->id)->where('worker_id', $viewer->id)->first(['ulid', 'status']);

        return $application === null ? null : ['ulid' => $application->ulid, 'status' => $application->status->value];
    }
}

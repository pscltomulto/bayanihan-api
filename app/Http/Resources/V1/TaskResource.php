<?php

namespace App\Http\Resources\V1;

use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Events\ChatMessageSent;
use App\Http\Resources\V1\Concerns\TaskBlocks;
use App\Models\Application;
use App\Models\Dispute;
use App\Models\Rating;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The task detail. The exact pin (location) goes only to viewers allowed by
 * TaskPolicy::viewExactLocation (golden rule 7); moderation, the cancel
 * fields and the applications bookkeeping only to the poster. worker is the
 * picked worker for the poster and that worker; my_application is the
 * viewer's own application, never the poster's. chat_channel is the
 * current pairing's broadcast channel, for the same two. distance_km is measured to
 * approx_location from $origin, when given. dispute, rating and
 * cancel_request are the two parties' only; rating shows the other side's
 * rating only once it is visible (decision 0007).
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
            'dispute' => $isPoster || $isWorker ? $this->disputeBlock($task) : null,
            'rating' => $isPoster || $isWorker ? $this->ratingBlock($task, $viewer, $request) : null,
            'cancel_request' => $isPoster || $isWorker ? $this->cancelRequestBlock($task) : null,
            'no_start_cancel_at' => $this->when($isPoster, fn () => $this->noStartCancelAt($task)?->toIso8601ZuluString()),
            'created_at' => $task->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * When the poster may cancel an assigned task alone: the deadline or
     * timers.no_start_hours after the pick, whichever comes first (decision 0007 Q3).
     */
    public static function noStartCancelAt(Task $task): ?Carbon
    {
        if ($task->status !== TaskStatus::Assigned || $task->accepted_at === null) {
            return null;
        }

        $due = $task->accepted_at->copy()->addHours((int) Settings::get('timers.no_start_hours'));

        return ($task->deadline_at->lessThan($due) ? $task->deadline_at->copy() : $due)->utc();
    }

    /**
     * @return array{ulid: string, status: string, reason: string, opened_by: string, response_due_at: string, decision_due_at: string}|null
     */
    private function disputeBlock(Task $task): ?array
    {
        $dispute = Dispute::query()->where('task_id', $task->id)->orderByDesc('id')->first();

        if ($dispute === null) {
            return null;
        }

        return [
            'ulid' => $dispute->ulid,
            'status' => $dispute->status->value,
            'reason' => $dispute->reason->value,
            'opened_by' => $dispute->opened_by === $task->poster_id ? 'poster' : 'worker',
            'response_due_at' => $dispute->response_due_at->toIso8601ZuluString(),
            'decision_due_at' => $dispute->decision_due_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array{mine: array<string, mixed>|null, theirs: array<string, mixed>|null, can_rate: bool, rate_until: string}|null
     */
    private function ratingBlock(Task $task, User $viewer, Request $request): ?array
    {
        if ($task->status !== TaskStatus::Completed || $task->completed_at === null) {
            return null;
        }

        $ratings = Rating::query()->where('task_id', $task->id)->get();
        $mine = $ratings->firstWhere('from_user_id', $viewer->id);
        $theirs = $ratings->first(fn (Rating $rating) => $rating->from_user_id !== $viewer->id && $rating->visible);
        $rateUntil = $task->completed_at->copy()->addDays((int) Settings::get('timers.rating_window_days'));

        return [
            'mine' => $mine === null ? null : (new RatingResource($mine))->toArray($request),
            'theirs' => $theirs === null ? null : (new RatingResource($theirs))->toArray($request),
            'can_rate' => $mine === null && ! now()->greaterThan($rateUntil),
            'rate_until' => $rateUntil->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array{requested_by: string, requested_at: string}|null
     */
    private function cancelRequestBlock(Task $task): ?array
    {
        if ($task->cancel_requested_by === null || $task->cancel_requested_at === null) {
            return null;
        }

        return [
            'requested_by' => $task->cancel_requested_by === $task->poster_id ? 'poster' : 'worker',
            'requested_at' => $task->cancel_requested_at->toIso8601ZuluString(),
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

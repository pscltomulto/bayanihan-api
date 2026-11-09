<?php

namespace App\Services;

use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\NotificationKind;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\AlreadyApplied;
use App\Exceptions\Domain\ApplicationNotPending;
use App\Exceptions\Domain\ApplicationsClosed;
use App\Exceptions\Domain\ContentBlocked;
use App\Exceptions\Domain\DeadlinePassed;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\ReleasedFromTask;
use App\Exceptions\Domain\TaskUnderReview;
use App\Exceptions\Domain\TierTooLow;
use App\Exceptions\Domain\WorkerUnavailable;
use App\Models\Application;
use App\Models\ApplicationMessage;
use App\Models\ApplicationPhoto;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use App\Models\UserCategoryStat;
use App\Models\UserStats;
use App\Notifications\TaskNotice;
use App\Support\Geo;
use App\Support\JpegImage;
use App\Support\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use MatanYadaev\EloquentSpatial\Objects\Point;
use RuntimeException;
use Throwable;

/**
 * Applications to a task. Lock order (decision 0005): the users row (the
 * poster's, or the worker's when applying), the task row, application rows,
 * user_stats. Each method takes a subsequence of that order and never goes
 * backwards.
 */
class ApplicationService
{
    public const PHOTO_DISK = 'applications';

    public const PHOTO_MAX_SIDE = 1600;

    public const LOCAL_TIMEZONE = 'Asia/Manila';

    public function __construct(
        private readonly ModerationFilter $moderation,
        private readonly ContactMasker $masker,
    ) {}

    /**
     * Apply to an open task. The photos are re-encoded and written before the
     * transaction; any failure deletes them again.
     *
     * @param  array{earliest_start_at: string, note?: string|null, lat?: float|int|string|null, lng?: float|int|string|null}  $data  validated request fields
     * @param  list<UploadedFile>  $photos
     */
    public function apply(User $worker, Task $task, array $data, array $photos): Application
    {
        $ulid = (string) Str::ulid();
        $paths = [];

        // Refuse before paying for photo decoding; insert() re-checks under the lock.
        $this->ensureMayApply($worker, Task::query()->whereKey($task->id)->firstOrFail());

        try {
            foreach ($photos as $i => $photo) {
                $path = "applications/{$ulid}/".Str::random(40).'.jpg';

                if (! Storage::disk(self::PHOTO_DISK)->put($path, JpegImage::reencode($photo, "photos.{$i}", self::PHOTO_MAX_SIDE))) {
                    throw new RuntimeException('The photo could not be stored.');
                }

                $paths[] = $path;
            }

            return DB::transaction(fn (): Application => $this->insert($worker, $task, $data, $ulid, $paths), 3);
        } catch (UniqueConstraintViolationException) {
            $this->deletePhotos($paths);
            $existing = Application::query()->where('task_id', $task->id)->where('worker_id', $worker->id)->value('ulid');

            throw new AlreadyApplied((string) $existing);
        } catch (Throwable $e) {
            $this->deletePhotos($paths);

            throw $e;
        }
    }

    /**
     * The worker takes back a pending application. A retry is a no-op; a slot
     * freed on a task closed as full opens applications again. Standing is
     * not touched (decision 0005).
     */
    public function withdraw(User $worker, Application $application): void
    {
        DB::transaction(function () use ($worker, $application): void {
            $task = Task::query()->whereKey($application->task_id)->lockForUpdate()->firstOrFail();
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($application->status === ApplicationStatus::Withdrawn) {
                return;
            }

            if ($application->status !== ApplicationStatus::Pending) {
                throw new ApplicationNotPending($application->status->value);
            }

            $starred = $application->shortlisted;
            $application->forceFill(['status' => ApplicationStatus::Withdrawn, 'decided_at' => now(), 'shortlisted' => false])->save();

            $count = $task->applicant_count - 1;
            $reopen = $task->applications_closed_reason === ApplicationsClosedReason::Full && $count < (int) Settings::get('limits.max_applicants');

            $task->forceFill([
                'applicant_count' => $count,
                'shortlist_count' => $task->shortlist_count - ($starred ? 1 : 0),
            ] + ($reopen ? ['applications_open' => true, 'applications_closed_reason' => null] : []))->save();

            User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                NotificationKind::ApplicantWithdrew, 'An applicant withdrew', "{$worker->display_name} withdrew from \"{$task->title}\"", $task->ulid,
            ));
        }, 3);
    }

    /**
     * Star or unstar a pending application while the task is open. Sending the
     * current value again changes nothing.
     */
    public function setShortlisted(Application $application, bool $shortlisted): Application
    {
        return DB::transaction(function () use ($application, $shortlisted): Application {
            $task = Task::query()->whereKey($application->task_id)->lockForUpdate()->firstOrFail();
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($task->status !== TaskStatus::Open) {
                throw new InvalidTransition($task->status->value);
            }

            if ($application->status !== ApplicationStatus::Pending) {
                throw new ApplicationNotPending($application->status->value);
            }

            if ($application->shortlisted !== $shortlisted) {
                $max = (int) Settings::get('limits.max_shortlist');

                if ($shortlisted && $task->shortlist_count >= $max) {
                    throw new LimitReached('max_shortlist', $max);
                }

                $application->forceFill(['shortlisted' => $shortlisted])->save();
                $task->forceFill(['shortlist_count' => $task->shortlist_count + ($shortlisted ? 1 : -1)])->save();
            }

            return $application->setRelation('task', $task);
        }, 3);
    }

    /**
     * Stop new applications for good. The poster can still pick from the
     * pending applicants. Closing again changes nothing.
     */
    public function closeApplications(Task $task): Task
    {
        return DB::transaction(function () use ($task): Task {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->status !== TaskStatus::Open) {
                throw new InvalidTransition($task->status->value);
            }

            if ($task->applications_closed_reason !== ApplicationsClosedReason::PosterClosed) {
                $task->forceFill(['applications_open' => false, 'applications_closed_reason' => ApplicationsClosedReason::PosterClosed, 'applications_closed_by_poster' => true])->save();
            }

            return $task;
        }, 3);
    }

    /**
     * One question before the pick, at most limits.max_questions per side.
     * Contact details are masked, also a number spread over this sender's
     * messages, and only the masked text is stored; the other side is told
     * without the text.
     */
    public function postMessage(User $sender, Application $application, string $body): ApplicationMessage
    {
        return DB::transaction(function () use ($sender, $application, $body): ApplicationMessage {
            $task = Task::query()->whereKey($application->task_id)->lockForUpdate()->firstOrFail();
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($task->status !== TaskStatus::Open) {
                throw new InvalidTransition($task->status->value, 'Questions close once a worker is picked.');
            }

            if ($application->status !== ApplicationStatus::Pending) {
                throw new ApplicationNotPending($application->status->value);
            }

            if ($this->moderation->check(['body' => $body])->action === ModerationResult::BLOCK) {
                throw new ContentBlocked(['body']);
            }

            $fromWorker = $sender->id === $application->worker_id;
            $counter = $fromWorker ? 'worker_questions' : 'poster_questions';
            $max = (int) Settings::get('limits.max_questions');

            if ($application->{$counter} >= $max) {
                throw new LimitReached('max_questions', $max);
            }

            /** @var list<string> $previous */
            $previous = ApplicationMessage::query()->where('application_id', $application->id)->where('sender_id', $sender->id)
                ->orderBy('id')->pluck('body')->all();
            $message = (new ApplicationMessage)->forceFill([
                'application_id' => $application->id,
                'sender_id' => $sender->id,
                'body' => $this->masker->maskAcross($previous, $body),
            ]);
            $message->save();
            $application->forceFill([$counter => $application->{$counter} + 1])->save();

            User::withTrashed()->findOrFail($fromWorker ? $task->poster_id : $application->worker_id)->notify(new TaskNotice(
                NotificationKind::QuestionReceived, 'New question', "You have a new question about \"{$task->title}\".", $task->ulid,
            ));

            return $message->setRelation('application', $application);
        }, 3);
    }

    /**
     * The poster picks a worker: the task is assigned, every other pending
     * application becomes not_selected. No money moves (the points are already
     * in escrow). A replay of the same pick returns the task unchanged.
     */
    public function accept(Application $application): Task
    {
        return DB::transaction(function () use ($application): Task {
            $task = Task::query()->whereKey($application->task_id)->firstOrFail();
            User::withTrashed()->whereKey($task->poster_id)->lockForUpdate()->firstOrFail();
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            $pending = Application::query()->where('task_id', $task->id)
                ->where(fn ($q) => $q->where('status', ApplicationStatus::Pending)->orWhere('id', $application->id))
                ->orderBy('id')->lockForUpdate()->get();
            /** @var Application $application */
            $application = $pending->firstWhere('id', $application->id);

            if ($task->status === TaskStatus::Assigned && $task->worker_id === $application->worker_id && $application->status === ApplicationStatus::Accepted) {
                return $task;
            }

            if ($task->status !== TaskStatus::Open) {
                throw new InvalidTransition($task->status->value);
            }

            if ($task->moderation !== TaskModeration::Clean) {
                throw new TaskUnderReview;
            }

            if ($task->deadline_at->isPast()) {
                throw new DeadlinePassed;
            }

            if ($application->status !== ApplicationStatus::Pending) {
                throw new ApplicationNotPending($application->status->value);
            }

            $worker = User::withTrashed()->whereKey($application->worker_id)->firstOrFail();

            if ($worker->trashed() || $worker->status !== UserStatus::Active) {
                throw new WorkerUnavailable;
            }

            $now = now();
            $updated = Task::query()->whereKey($task->id)->where('status', TaskStatus::Open)->where('version', $task->version)->update([
                'status' => TaskStatus::Assigned,
                'worker_id' => $worker->id,
                'accepted_at' => $now,
                'applications_open' => false,
                'applications_closed_reason' => ApplicationsClosedReason::Accepted,
                'applicant_count' => 0,
                'shortlist_count' => 0,
                'version' => $task->version + 1,
                'updated_at' => $now,
            ]);

            if ($updated !== 1) {
                throw new LogicException('The locked open task changed under the lock.');
            }

            $application->forceFill(['status' => ApplicationStatus::Accepted, 'decided_at' => $now])->save();
            $others = $pending->where('id', '!=', $application->id);
            Application::query()->whereIn('id', $others->pluck('id'))->update(['status' => ApplicationStatus::NotSelected, 'decided_at' => $now, 'updated_at' => $now]);

            $worker->notify(new TaskNotice(NotificationKind::Accepted, 'You got the task', "You were picked for \"{$task->title}\".", $task->ulid));
            $notice = new TaskNotice(NotificationKind::NotSelected, 'Not selected', "Someone else was picked for \"{$task->title}\".", $task->ulid);
            User::query()->whereIn('id', $others->pluck('worker_id'))->get()->each->notify($notice);

            return $task->refresh();
        }, 3);
    }

    /**
     * @param  array{earliest_start_at: string, note?: string|null, lat?: float|int|string|null, lng?: float|int|string|null}  $data
     * @param  list<string>  $paths
     */
    private function insert(User $worker, Task $task, array $data, string $ulid, array $paths): Application
    {
        // The worker's row is locked and re-read so an apply racing a suspension
        // either lands before it (and is withdrawn by it) or is refused.
        $worker = User::withTrashed()->whereKey($worker->id)->lockForUpdate()->firstOrFail();

        if ($worker->trashed() || $worker->status === UserStatus::Closed) {
            throw new AccountClosed;
        }

        if ($worker->status === UserStatus::Suspended) {
            throw new AccountSuspended;
        }

        $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

        $this->ensureMayApply($worker, $task);

        $now = now();

        $start = $this->earliestStart($data['earliest_start_at'], $task, $now);
        $note = $this->note($data['note'] ?? null);

        $stats = UserStats::query()->whereKey($worker->id)->firstOrFail();
        $categoryDone = (int) UserCategoryStat::query()->where('user_id', $worker->id)->where('category_id', $task->category_id)->value('completed_count');
        $distance = isset($data['lat'], $data['lng'])
            ? (int) round(Geo::distance(new Point((float) $data['lat'], (float) $data['lng'], 4326), $task->approx_location))
            : null;

        $application = (new Application)->forceFill([
            'ulid' => $ulid,
            'task_id' => $task->id,
            'worker_id' => $worker->id,
            'note' => $note,
            'earliest_start_at' => $start,
            'distance_m' => $distance,
            'category_done' => $categoryDone,
            'match_score' => MatchScore::compute($stats->rating_avg, $stats->rating_count, $stats->tasks_done, $categoryDone, $start, $task->deadline_at, $now),
            'shortlisted' => false,
            'poster_questions' => 0,
            'worker_questions' => 0,
            'status' => ApplicationStatus::Pending,
        ]);
        $application->save();

        foreach ($paths as $sort => $path) {
            (new ApplicationPhoto)->forceFill(['application_id' => $application->id, 'path' => $path, 'sort' => $sort])->save();
        }

        $max = (int) Settings::get('limits.max_applicants');
        $count = $task->applicant_count + 1;
        $full = $count >= $max;

        $task->forceFill([
            'applicant_count' => $count,
            'first_applicant_at' => $task->first_applicant_at ?? $now,
        ] + ($full ? ['applications_open' => false, 'applications_closed_reason' => ApplicationsClosedReason::Full] : []))->save();

        $poster = User::withTrashed()->findOrFail($task->poster_id);
        $poster->notify(new TaskNotice(NotificationKind::NewApplicant, 'New applicant', "{$worker->display_name} applied to \"{$task->title}\"", $task->ulid));

        if ($full) {
            $poster->notify(new TaskNotice(NotificationKind::ApplicationsFull, 'Applications full', "{$count} people applied to \"{$task->title}\". Pick one or close the task.", $task->ulid));
        }

        return $application->setRelation('task', $task)->load('photos');
    }

    private function ensureMayApply(User $worker, Task $task): void
    {
        if ($worker->tier === Tier::PhoneVerified) {
            throw new TierTooLow('Complete your profile before applying.');
        }

        if ($task->status !== TaskStatus::Open) {
            throw $task->status === TaskStatus::Assigned
                ? new ApplicationsClosed(ApplicationsClosedReason::Accepted)
                : new InvalidTransition($task->status->value);
        }

        if ($task->moderation !== TaskModeration::Clean) {
            throw new TaskUnderReview;
        }

        if (TaskReleasedWorker::query()->where('task_id', $task->id)->where('worker_id', $worker->id)->exists()) {
            throw new ReleasedFromTask;
        }

        $existing = Application::query()->where('task_id', $task->id)->where('worker_id', $worker->id)->value('ulid');

        if ($existing !== null) {
            throw new AlreadyApplied((string) $existing);
        }

        if (! $task->applications_open) {
            throw new ApplicationsClosed($task->applications_closed_reason ?? ApplicationsClosedReason::PosterClosed);
        }

        if ($task->deadline_at->lessThanOrEqualTo(now())) {
            throw new DeadlinePassed;
        }
    }

    /**
     * A start before now counts as now; before today in Manila, or at or after
     * the deadline, is refused.
     */
    private function earliestStart(string $value, Task $task, Carbon $now): Carbon
    {
        $start = Carbon::parse($value)->utc();

        if ($start->lessThan($now->copy()->setTimezone(self::LOCAL_TIMEZONE)->startOfDay())) {
            throw ValidationException::withMessages(['earliest_start_at' => 'The start time cannot be before today.']);
        }

        if ($start->greaterThanOrEqualTo($task->deadline_at)) {
            throw ValidationException::withMessages(['earliest_start_at' => 'The start time must be before the task deadline.']);
        }

        return $start->lessThan($now) ? $now->copy() : $start;
    }

    private function note(?string $note): ?string
    {
        if ($note === null || $note === '') {
            return null;
        }

        if ($this->moderation->check(['note' => $note])->action === ModerationResult::BLOCK) {
            throw new ContentBlocked(['note']);
        }

        return $this->masker->mask($note);
    }

    /**
     * @param  list<string>  $paths
     */
    private function deletePhotos(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::PHOTO_DISK)->delete($paths);
        }
    }
}

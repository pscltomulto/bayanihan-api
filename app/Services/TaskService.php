<?php

namespace App\Services;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\ApplicationsClosedReason;
use App\Enums\ApplicationStatus;
use App\Enums\CompletedBy;
use App\Enums\DisputeOutcome;
use App\Enums\LocationSource;
use App\Enums\NotificationKind;
use App\Enums\StandingReason;
use App\Enums\TaskCancelReason;
use App\Enums\TaskModeration;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Exceptions\Domain\AccountReviewPending;
use App\Exceptions\Domain\AccountSuspended;
use App\Exceptions\Domain\CancelNeedsAgreement;
use App\Exceptions\Domain\CancelRequestCooldown;
use App\Exceptions\Domain\CancelRequestPending;
use App\Exceptions\Domain\ContentBlocked;
use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\LimitReached;
use App\Exceptions\Domain\PointsOverTierLimit;
use App\Exceptions\Domain\TierTooLow;
use App\Models\AdminUser;
use App\Models\Application;
use App\Models\Category;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\TaskPhoto;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use App\Models\UserStats;
use App\Notifications\TaskNotice;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Support\Geo;
use App\Support\JpegImage;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Collection;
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
 * Task lifecycle. Every status change locks the task row, checks the current
 * status and bumps version (golden rule 6); money moves through WalletService.
 */
class TaskService
{
    public const PHOTO_DISK = 'public';

    public const PHOTO_MAX_SIDE = 1600;

    public const REUSE_RADIUS_M = 50;

    public const CANCEL_GRACE_MINUTES = 60;

    public const WORK_DISK = 'proofs';

    public const PROOF_NOTE_MAX = 300;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly FeeCalculator $fees,
        private readonly BarangayLocator $barangays,
        private readonly ModerationFilter $moderation,
        private readonly StandingService $standing,
        private readonly ChatService $chat,
        private readonly ContactMasker $masker,
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
    ) {}

    /**
     * Post a task and lock its points in escrow, all or nothing (decision 0004).
     * Returns the task and whether it was created now (false: the key was replayed).
     *
     * @param  array{title: string, description: string, category: string, points: int, deadline_at: string, lat: float|int|string, lng: float|int|string, location_source: string, landmark?: string|null, address_text?: string|null, barangay?: string|null, proof_photos_required?: bool|int|string}  $data  validated request fields
     * @return array{0: Task, 1: bool}
     */
    public function create(User $poster, array $data, string $createKey): array
    {
        return DB::transaction(function () use ($poster, $data, $createKey): array {
            $poster = User::query()->whereKey($poster->id)->lockForUpdate()->firstOrFail();
            $category = Category::query()->where('key', $data['category'])->where('active', true)->first()
                ?? throw ValidationException::withMessages(['category' => 'The selected category is invalid.']);
            $deadline = Carbon::parse($data['deadline_at'])->utc();
            $points = (int) $data['points'];

            $existing = Task::withTrashed()->where('poster_id', $poster->id)->where('create_key', $createKey)->lockForUpdate()->first();

            if ($existing !== null) {
                if ($existing->trashed() || $existing->title !== $data['title'] || $existing->points !== $points
                    || $existing->category_id !== $category->id || ! $existing->deadline_at->equalTo($deadline)) {
                    throw new IdempotencyConflict;
                }

                return [$existing, false];
            }

            $this->ensureMayPost($poster);
            $this->ensurePointsAllowed($poster, $points);
            $this->ensureDeadlineAllowed($deadline);
            $this->ensureOpenTaskSlot($poster);

            $fields = ['title' => $data['title'], 'description' => $data['description'], 'landmark' => $data['landmark'] ?? null, 'address_text' => $data['address_text'] ?? null];
            $verdict = $this->moderation->check($fields);

            if ($verdict->action === ModerationResult::BLOCK) {
                throw new ContentBlocked($verdict->fields);
            }

            $fee = $this->fees->taskFee($points);
            $pin = new Point((float) $data['lat'], (float) $data['lng'], 4326);
            $anchor = $this->anchorNear($poster, $pin);
            $barangay = $this->barangays->override($pin, $data['barangay'] ?? null)
                ?? ($anchor !== null && $this->barangays->contains($anchor->barangay, $pin) ? $anchor->barangay : null)
                ?? $this->barangays->nearestOrFail($pin);

            $task = (new Task)->forceFill([
                'poster_id' => $poster->id,
                'category_id' => $category->id,
                'barangay_id' => $barangay->id,
                'title' => $data['title'],
                'description' => $data['description'],
                'points' => $points,
                'fee' => $fee,
                'approx_location' => $anchor !== null ? $anchor->approx_location : $this->approximate($pin),
                'approx_anchor' => $anchor === null,
                'location_source' => LocationSource::from($data['location_source']),
                'deadline_at' => $deadline,
                'status' => TaskStatus::Open,
                'moderation' => $verdict->action === ModerationResult::REVIEW ? TaskModeration::Held : TaskModeration::Clean,
                'standing_band' => StandingService::band((int) UserStats::query()->whereKey($poster->id)->valueOrFail('standing')),
                'proof_photos_required' => (bool) ($data['proof_photos_required'] ?? false),
                'version' => 0,
                'create_key' => $createKey,
            ]);
            $task->save();

            (new TaskLocation)->forceFill([
                'task_id' => $task->id,
                'location' => $pin,
                'landmark' => $fields['landmark'],
                'address_text' => $fields['address_text'],
            ])->save();

            UserStats::query()->whereKey($poster->id)->increment('tasks_posted');

            $this->wallets->lockForTask($task);
            $this->standing->scheduleBandRefresh($poster->id);

            return [$task->refresh(), true];
        }, 3);
    }

    /**
     * What posting $points would cost, read-only (decision 0004 #15): the fee
     * the server will charge, the worker's share, the available balance and the
     * tier's maximum offer.
     *
     * @return array{points: int, fee: int, worker_receives: int, available: int, max_points: int}
     */
    public function quote(User $user, int $points): array
    {
        $fee = $this->fees->taskFee($points);

        return [
            'points' => $points,
            'fee' => $fee,
            'worker_receives' => $points - $fee,
            'available' => (int) $user->wallet()->value('available'),
            'max_points' => $this->maxPoints($user),
        ];
    }

    /**
     * The highest offer the user's tier allows; tier 0 can't post.
     */
    public function maxPoints(User $user): int
    {
        return match ($user->tier) {
            Tier::PhoneVerified => 0,
            Tier::ProfileComplete => (int) Settings::get('limits.tier1_max_task'),
            Tier::IdVerified => (int) Settings::get('limits.tier2_max_task'),
        };
    }

    /**
     * The poster cancels an open task (held included) and gets the whole escrow
     * back; pending applications expire (decision 0005 #16) and the poster may
     * lose standing (cancelCostsStanding). An assigned task nobody started
     * can be cancelled alone once its no-start time has come (cancelNotStarted).
     * A repeat of a cancel that already went through writes nothing (decision
     * 0004 #2); any other status is an invalid transition.
     */
    public function cancel(Task $task): Task
    {
        return DB::transaction(function () use ($task): Task {
            User::withTrashed()->whereKey($task->poster_id)->lockForUpdate()->firstOrFail();
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->status === TaskStatus::Cancelled && in_array($task->cancel_reason, [TaskCancelReason::PosterCancelled, TaskCancelReason::NoStart], true)) {
                return $task;
            }

            if ($task->status === TaskStatus::Assigned) {
                return $this->cancelNotStarted($task);
            }

            if ($task->status !== TaskStatus::Open) {
                throw new InvalidTransition($task->status->value, 'Only an open task, or an assigned one the worker has not started, can be cancelled.');
            }

            $now = now();
            $this->guardedUpdate($task, TaskStatus::Open, [
                'status' => TaskStatus::Cancelled,
                'cancel_reason' => TaskCancelReason::PosterCancelled,
                'cancelled_at' => $now,
                'applications_open' => false,
                'applicant_count' => 0,
                'shortlist_count' => 0,
            ]);

            $applications = Application::query()->where('task_id', $task->id)->orderBy('id')->lockForUpdate()->get();
            $pending = $applications->where('status', ApplicationStatus::Pending);
            $penalise = $this->cancelCostsStanding($task, $applications, $now);
            Application::query()->whereIn('id', $pending->pluck('id'))->update(['status' => ApplicationStatus::Expired, 'decided_at' => $now, 'updated_at' => $now]);

            if ($penalise) {
                $this->standing->penalise($task->poster_id, StandingReason::PosterCancelled, $task);
            }

            $this->wallets->refundPoster($task);

            $notice = new TaskNotice(NotificationKind::Cancelled, 'Task cancelled', "\"{$task->title}\" was cancelled.", $task->ulid);
            User::query()->whereIn('id', $pending->pluck('worker_id'))->get()->each->notify($notice);

            return $task->refresh();
        }, 3);
    }

    /**
     * The no-start cancel under the caller's poster and task locks (decision
     * 0007 Q2, Q3): from Task::noStartCancelAt() the poster cancels alone
     * with a full refund and no standing change to either side. The worker
     * loses the pin at once; their application stays accepted.
     */
    private function cancelNotStarted(Task $task): Task
    {
        $due = $task->noStartCancelAt();

        if ($due === null || now()->lessThan($due)) {
            throw new CancelNeedsAgreement((string) $due?->toIso8601ZuluString());
        }

        $this->endAssigned($task, TaskCancelReason::NoStart);
        /** @var int $workerId */
        $workerId = $task->worker_id;
        $this->chat->system($task, "{$this->nameOf(User::withTrashed()->findOrFail($task->poster_id))} cancelled the task because it was not started.");
        User::withTrashed()->findOrFail($workerId)->notify(new TaskNotice(
            NotificationKind::Cancelled, 'Task cancelled', "\"{$task->title}\" was cancelled because it was not started in time.", $task->ulid,
        ));

        return $task->refresh();
    }

    /**
     * Either party of an assigned task asks to cancel it (decision 0007 Q4).
     * The request changes no version; the other party is told. A repeat by
     * the same side answers the task; a request while the other side's is
     * pending is refused, since accepting theirs does the job. After a side's
     * request is withdrawn or declined, that side waits
     * timers.cancel_request_cooldown_hours before asking again (fix round 1).
     */
    public function requestCancel(User $user, Task $task): Task
    {
        return DB::transaction(function () use ($user, $task): Task {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->status !== TaskStatus::Assigned) {
                throw new InvalidTransition($task->status->value, 'Only an assigned task the worker has not started can be cancelled by agreement.');
            }

            if ($task->cancel_requested_by === $user->id) {
                return $task;
            }

            if ($task->cancel_requested_by !== null) {
                throw new CancelRequestPending($task->cancel_requested_by === $task->poster_id ? 'poster' : 'worker');
            }

            $cooldown = $user->id === $task->poster_id ? $task->poster_cancel_cooldown_until : $task->worker_cancel_cooldown_until;

            if ($cooldown !== null && now()->lessThan($cooldown)) {
                throw new CancelRequestCooldown($cooldown->utc()->toIso8601ZuluString());
            }

            Task::query()->whereKey($task->id)->update(['cancel_requested_by' => $user->id, 'cancel_requested_at' => now(), 'updated_at' => now()]);

            $name = $this->nameOf($user);
            $this->chat->system($task, "{$name} asked to cancel the task.");
            /** @var int $other */
            $other = $user->id === $task->poster_id ? $task->worker_id : $task->poster_id;
            User::withTrashed()->findOrFail($other)->notify(new TaskNotice(
                NotificationKind::CancelRequested, 'Cancel requested', "{$name} asked to cancel \"{$task->title}\". Accept or decline in the task.", $task->ulid,
            ));

            return $task->refresh();
        }, 3);
    }

    /**
     * The other party agrees to the pending request: the task is cancelled
     * with a full refund and the poster loses standing whoever asked
     * (decision 0007 Q2). A repeat after the mutual cancel answers the task
     * and writes nothing. Locks like cancel: the poster, then the task, then
     * user_stats before wallets.
     */
    public function acceptCancel(User $user, Task $task): Task
    {
        return DB::transaction(function () use ($user, $task): Task {
            User::withTrashed()->whereKey($task->poster_id)->lockForUpdate()->firstOrFail();
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->status === TaskStatus::Cancelled && $task->cancel_reason === TaskCancelReason::Mutual) {
                return $task;
            }

            if ($task->status !== TaskStatus::Assigned || $task->cancel_requested_by === null || $task->cancel_requested_by === $user->id) {
                throw new InvalidTransition($task->status->value, 'There is no cancel request from the other side to accept.');
            }

            $requester = $task->cancel_requested_by;
            $this->standing->penalise($task->poster_id, StandingReason::PosterCancelled, $task);
            $this->endAssigned($task, TaskCancelReason::Mutual);

            $this->chat->system($task, "{$this->nameOf($user)} agreed to cancel the task.");
            User::withTrashed()->findOrFail($requester)->notify(new TaskNotice(
                NotificationKind::Cancelled, 'Task cancelled', "\"{$task->title}\" was cancelled as you asked.", $task->ulid,
            ));

            return $task->refresh();
        }, 3);
    }

    /**
     * The requester withdraws a pending request, or the other side declines
     * it; either way the requester's side starts its cooldown. With nothing
     * pending an assigned task is answered as it is.
     */
    public function withdrawCancelRequest(User $user, Task $task): Task
    {
        return DB::transaction(function () use ($user, $task): Task {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->cancel_requested_by === null) {
                return $task->status === TaskStatus::Assigned ? $task : throw new InvalidTransition($task->status->value, 'There is no cancel request to withdraw or decline.');
            }

            $withdrawn = $task->cancel_requested_by === $user->id;
            $cooldown = $task->cancel_requested_by === $task->poster_id ? 'poster_cancel_cooldown_until' : 'worker_cancel_cooldown_until';
            Task::query()->whereKey($task->id)->update([
                'cancel_requested_by' => null,
                'cancel_requested_at' => null,
                $cooldown => now()->addHours((int) Settings::get('timers.cancel_request_cooldown_hours')),
                'updated_at' => now(),
            ]);
            $this->chat->system($task, $withdrawn ? "{$this->nameOf($user)} withdrew the cancel request." : "{$this->nameOf($user)} declined to cancel the task.");

            return $task->refresh();
        }, 3);
    }

    /**
     * An assigned task ends cancelled with the whole escrow back to the
     * poster, under the caller's poster and task locks. The worker stays on
     * the task for the chat but loses the pin at once.
     */
    private function endAssigned(Task $task, TaskCancelReason $reason): void
    {
        $now = now();
        $this->guardedUpdate($task, TaskStatus::Assigned, [
            'status' => TaskStatus::Cancelled,
            'cancel_reason' => $reason,
            'cancelled_at' => $now,
            'cancel_requested_by' => null,
            'cancel_requested_at' => null,
        ]);
        TaskLocation::query()->whereKey($task->id)->update(['hidden_at' => $now, 'updated_at' => $now]);
        $this->wallets->refundPoster($task);
    }

    /**
     * An open task (held and hidden included) whose deadline passed without a
     * pick: cancelled with reason expired and the whole escrow refunded; the
     * applicants still waiting are told. No standing change (decision 0006,
     * S3). Null, with nothing written, unless the task is still open and past
     * its deadline under the lock. Locks like cancel: the poster, then the task.
     */
    public function expire(Task $task): ?Task
    {
        return DB::transaction(function () use ($task): ?Task {
            User::withTrashed()->whereKey($task->poster_id)->lockForUpdate()->firstOrFail();
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->first();

            if ($task === null || $task->status !== TaskStatus::Open || $task->deadline_at->isFuture()) {
                return null;
            }

            $now = now();
            $this->guardedUpdate($task, TaskStatus::Open, [
                'status' => TaskStatus::Cancelled,
                'cancel_reason' => TaskCancelReason::Expired,
                'cancelled_at' => $now,
                'applications_open' => false,
                'applicant_count' => 0,
                'shortlist_count' => 0,
            ]);

            $applications = Application::query()->where('task_id', $task->id)->orderBy('id')->lockForUpdate()->get();
            $waiting = $applications->filter(fn (Application $a) => in_array($a->status, [ApplicationStatus::Pending, ApplicationStatus::NotSelected], true));
            Application::query()->whereIn('id', $waiting->pluck('id'))->update(['status' => ApplicationStatus::Expired, 'decided_at' => $now, 'updated_at' => $now]);

            $this->wallets->refundPoster($task);

            User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                NotificationKind::TaskExpired, 'Task expired', "\"{$task->title}\" reached its deadline without a worker. Your points are back.", $task->ulid,
            ));
            $notice = new TaskNotice(NotificationKind::TaskExpired, 'Task expired', "\"{$task->title}\" closed without a pick.", $task->ulid);
            User::query()->whereIn('id', $waiting->pluck('worker_id'))->get()->each->notify($notice);

            return $task->refresh();
        }, 3);
    }

    /**
     * The console's "Remove task" (decision 0008, Q9): an open task only;
     * assigned and later tasks go through a dispute instead.
     */
    public function adminRemove(Task $task, AdminUser $staff, string $reason): Task
    {
        return DB::transaction(function () use ($task, $staff, $reason): Task {
            $this->gate->authorize($staff, AdminAbility::TasksRemove);
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            $this->gate->assertNotSelf($staff, $task);

            $task = $this->removeOpen($task);
            $this->logger->write($staff, AdminAction::TaskRemove, $task, $reason, ['status' => TaskStatus::Open->value], ['status' => $task->status->value], $task->points);

            return $task;
        }, 3);
    }

    /**
     * Staff take an open task (held and hidden included) down: cancelled as
     * admin_removed with the whole escrow refunded and the applicants still
     * waiting told; no standing change (decision 0008, Q9 and Q11). The
     * caller passes the task row it has already locked and re-read in its
     * own transaction, which also writes the admin log.
     */
    public function removeOpen(Task $task): Task
    {
        if ($task->status !== TaskStatus::Open) {
            throw new InvalidTransition($task->status->value, 'Only an open task can be removed; an assigned one goes through a dispute.');
        }

        $now = now();
        $this->guardedUpdate($task, TaskStatus::Open, [
            'status' => TaskStatus::Cancelled,
            'cancel_reason' => TaskCancelReason::AdminRemoved,
            'cancelled_at' => $now,
            'applications_open' => false,
            'applicant_count' => 0,
            'shortlist_count' => 0,
        ]);

        $applications = Application::query()->where('task_id', $task->id)->orderBy('id')->lockForUpdate()->get();
        $waiting = $applications->filter(fn (Application $a) => in_array($a->status, [ApplicationStatus::Pending, ApplicationStatus::NotSelected], true));
        Application::query()->whereIn('id', $waiting->pluck('id'))->update(['status' => ApplicationStatus::Expired, 'decided_at' => $now, 'updated_at' => $now]);

        $this->wallets->refundPoster($task);

        $notice = new TaskNotice(NotificationKind::Cancelled, 'Task cancelled', "\"{$task->title}\" was removed by Bayanihan staff.", $task->ulid);
        User::query()->whereIn('id', $waiting->pluck('worker_id'))->get()->each->notify($notice);

        return $task->refresh();
    }

    /**
     * The accepted worker drops out before starting (decision 0005 #1, #2).
     * The task reopens with the not-selected applicants back in the running,
     * at most limits.max_reopens times; the dropout after that cancels the
     * task with a full refund. A retry returns the released application and
     * writes nothing.
     */
    public function releaseWorker(User $worker, Task $task, ?string $reason): Application
    {
        // Read before the transaction: a plain read inside it would fix the snapshot before the locks below wait, hiding a racing retry's commit.
        $notSelected = Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::NotSelected)->pluck('worker_id');

        return DB::transaction(function () use ($worker, $task, $reason, $notSelected): Application {
            // Not-selected applicants' rows are locked with the poster's (users before tasks) so a suspension can't land between the status check and the restore.
            $users = User::withTrashed()->whereKey([$task->poster_id, ...$notSelected])->orderBy('id')->lockForUpdate()->get();
            $active = $users->filter(fn (User $user) => $user->status === UserStatus::Active && $user->deleted_at === null)->modelKeys();
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if (TaskReleasedWorker::query()->where('task_id', $task->id)->where('worker_id', $worker->id)->exists()) {
                return Application::query()->where('task_id', $task->id)->where('worker_id', $worker->id)->firstOrFail()->load(['task', 'photos']);
            }

            if ($task->status !== TaskStatus::Assigned || $task->worker_id !== $worker->id) {
                throw new InvalidTransition($task->status->value, 'You can only drop out before the task starts.');
            }

            $applications = Application::query()->where('task_id', $task->id)->orderBy('id')->lockForUpdate()->get();
            /** @var Application $released */
            $released = $applications->firstWhere('worker_id', $worker->id);
            $now = now();

            $released->forceFill(['status' => ApplicationStatus::Released, 'decided_at' => $now, 'shortlisted' => false])->save();
            (new TaskReleasedWorker)->forceFill(['task_id' => $task->id, 'worker_id' => $worker->id, 'reason' => $reason, 'released_at' => $now])->save();
            UserStats::query()->whereKey($worker->id)->update(['dropouts' => DB::raw('dropouts + 1'), 'updated_at' => $now]);
            $this->standing->penalise($worker->id, StandingReason::WorkerDropout, $task);

            $waiting = $applications->filter(fn (Application $a) => in_array($a->status, [ApplicationStatus::Pending, ApplicationStatus::NotSelected], true));

            if ($task->reopen_count >= (int) Settings::get('limits.max_reopens')) {
                $this->guardedUpdate($task, TaskStatus::Assigned, [
                    'status' => TaskStatus::Cancelled,
                    'cancel_reason' => TaskCancelReason::WorkerDropout,
                    'cancelled_at' => $now,
                    'worker_id' => null,
                    'cancel_requested_by' => null,
                    'cancel_requested_at' => null,
                    'applications_open' => false,
                    'applicant_count' => 0,
                    'shortlist_count' => 0,
                ]);
                Application::query()->whereIn('id', $waiting->pluck('id'))->update(['status' => ApplicationStatus::Expired, 'decided_at' => $now, 'updated_at' => $now]);
                $this->wallets->refundPoster($task);

                $notice = new TaskNotice(NotificationKind::Cancelled, 'Task cancelled', "\"{$task->title}\" was cancelled.", $task->ulid);
                User::query()->whereIn('id', [$task->poster_id, ...$waiting->pluck('worker_id')])->get()->each->notify($notice);

                return $released->setRelation('task', $task->refresh())->load('photos');
            }

            $restored = $applications->filter(fn (Application $a) => $a->status === ApplicationStatus::NotSelected && in_array($a->worker_id, $active, true));
            Application::query()->whereIn('id', $restored->pluck('id'))->update(['status' => ApplicationStatus::Pending, 'decided_at' => null, 'updated_at' => $now]);
            $pending = Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::Pending);
            $count = (clone $pending)->count();
            $full = $count >= (int) Settings::get('limits.max_applicants');
            $closedReason = match (true) {
                $task->applications_closed_by_poster => ApplicationsClosedReason::PosterClosed,
                $full => ApplicationsClosedReason::Full,
                default => null,
            };

            $this->guardedUpdate($task, TaskStatus::Assigned, [
                'status' => TaskStatus::Open,
                'worker_id' => null,
                'accepted_at' => null,
                'cancel_requested_by' => null,
                'cancel_requested_at' => null,
                'poster_cancel_cooldown_until' => null,
                'worker_cancel_cooldown_until' => null,
                'reopen_count' => $task->reopen_count + 1,
                'reopened_at' => $now,
                'applicant_count' => $count,
                'shortlist_count' => (clone $pending)->where('shortlisted', true)->count(),
                'applications_open' => $closedReason === null,
                'applications_closed_reason' => $closedReason,
                'standing_band' => StandingService::band((int) UserStats::query()->whereKey($task->poster_id)->valueOrFail('standing')),
            ]);

            User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                NotificationKind::TaskReopened, 'Task reopened', "Your worker dropped out of \"{$task->title}\". Pick someone else.", $task->ulid,
            ));
            $notice = new TaskNotice(NotificationKind::TaskReopened, 'Task reopened', "You're back in the running for \"{$task->title}\".", $task->ulid);
            User::query()->whereIn('id', $restored->pluck('worker_id'))->get()->each->notify($notice);

            return $released->setRelation('task', $task->refresh())->load('photos');
        }, 3);
    }

    /**
     * The picked worker starts an assigned task (assigned -> in_progress), with
     * an optional check-in and 0 to limits.max_proof_photos "before" photos.
     * A check-in far from the pin, or none, flags the task; it never refuses
     * the start. A repeat by the same worker answers the started task and
     * keeps none of the new photos.
     *
     * @param  array{lat: float|int|string, lng: float|int|string}|null  $checkin
     * @param  list<UploadedFile>  $beforePhotos
     */
    public function start(User $worker, Task $task, ?array $checkin, array $beforePhotos): Task
    {
        $paths = $this->storeWorkPhotos($task, 'before', 'before_photos', $beforePhotos);

        try {
            [$task, $started] = DB::transaction(function () use ($worker, $task, $checkin, $paths): array {
                $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                $location = TaskLocation::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

                if ($task->status === TaskStatus::InProgress && $task->worker_id === $worker->id) {
                    return [$task, false];
                }

                if ($task->status !== TaskStatus::Assigned || $task->worker_id !== $worker->id) {
                    throw new InvalidTransition($task->status->value, 'Only the picked worker can start an assigned task.');
                }

                [$point, $distance, $flagged] = $this->checkin($location, $checkin);
                $location->forceFill(['start_location' => $point, 'start_distance_m' => $distance])->save();
                $this->guardedUpdate($task, TaskStatus::Assigned, [
                    'status' => TaskStatus::InProgress,
                    'started_at' => now(),
                    'checkin_flag' => $task->checkin_flag || $flagged,
                    'cancel_requested_by' => null,
                    'cancel_requested_at' => null,
                ]);
                $this->insertWorkPhotos($task, TaskPhotoKind::Before, $paths);

                $name = $this->nameOf($worker);
                $this->chat->system($task, "{$name} started the task.");
                User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                    NotificationKind::TaskStarted, 'Task started', "{$name} started \"{$task->title}\".", $task->ulid,
                ));

                return [$task->refresh(), true];
            }, 3);
        } catch (Throwable $e) {
            $this->deleteWorkPhotos($paths);

            throw $e;
        }

        if (! $started) {
            $this->deleteWorkPhotos($paths);
        }

        return $task;
    }

    /**
     * The worker reports the work done (in_progress -> proof_submitted) with
     * an optional masked note, a second check-in and the after photos: 1 to
     * limits.max_proof_photos when the poster asked for photos, else 0 to that.
     * The points release to the worker timers.auto_release_hours later unless
     * the poster confirms sooner. A repeat by the same worker answers the task
     * and keeps none of the new photos.
     *
     * @param  array{lat: float|int|string, lng: float|int|string}|null  $checkin
     * @param  list<UploadedFile>  $afterPhotos
     */
    public function submitProof(User $worker, Task $task, ?string $note, ?array $checkin, array $afterPhotos): Task
    {
        $paths = $this->storeWorkPhotos($task, 'after', 'photos', $afterPhotos);

        try {
            [$task, $submitted] = DB::transaction(function () use ($worker, $task, $note, $checkin, $paths): array {
                $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                $location = TaskLocation::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

                if ($task->status === TaskStatus::ProofSubmitted && $task->worker_id === $worker->id) {
                    return [$task, false];
                }

                if ($task->status !== TaskStatus::InProgress || $task->worker_id !== $worker->id) {
                    throw new InvalidTransition($task->status->value, 'Only the worker of a started task can report it done.');
                }

                $max = (int) Settings::get('limits.max_proof_photos');

                if (($task->proof_photos_required && $paths === []) || count($paths) > $max) {
                    throw ValidationException::withMessages(['photos' => $task->proof_photos_required
                        ? "Send 1 to {$max} photos of the finished work."
                        : "Send at most {$max} photos of the finished work."]);
                }

                if ($note !== null) {
                    if ($this->moderation->check(['note' => $note])->action === ModerationResult::BLOCK) {
                        throw new ContentBlocked(['note']);
                    }

                    $note = mb_substr($this->masker->mask($note), 0, self::PROOF_NOTE_MAX);
                }

                [$point, $distance, $flagged] = $this->checkin($location, $checkin);
                $location->forceFill(['proof_location' => $point, 'proof_distance_m' => $distance])->save();
                $now = now();
                $releaseAt = $now->copy()->addHours((int) Settings::get('timers.auto_release_hours'));
                $this->guardedUpdate($task, TaskStatus::InProgress, [
                    'status' => TaskStatus::ProofSubmitted,
                    'proof_submitted_at' => $now,
                    'auto_release_at' => $releaseAt,
                    'proof_note' => $note,
                    'checkin_flag' => $task->checkin_flag || $flagged,
                ]);
                $this->insertWorkPhotos($task, TaskPhotoKind::Proof, $paths);

                $name = $this->nameOf($worker);
                $when = $releaseAt->copy()->setTimezone((string) config('app.display_timezone'))->format('M j, g:i A');
                $this->chat->system($task, "{$name} reported the work done.");
                User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                    NotificationKind::ProofSubmitted, 'Work reported done', "{$name} says the work is done. Points release to {$name} on {$when} unless you confirm sooner.", $task->ulid,
                ));

                return [$task->refresh(), true];
            }, 3);
        } catch (Throwable $e) {
            $this->deleteWorkPhotos($paths);

            throw $e;
        }

        if (! $submitted) {
            $this->deleteWorkPhotos($paths);
        }

        return $task;
    }

    /**
     * The poster agrees the work is done (proof_submitted -> completed). A
     * task already completed, by the poster or the automatic release, answers
     * as it is and writes nothing.
     */
    public function confirm(User $poster, Task $task): Task
    {
        return DB::transaction(function () use ($poster, $task): Task {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->status === TaskStatus::Completed) {
                return $task;
            }

            if ($task->status !== TaskStatus::ProofSubmitted || $task->poster_id !== $poster->id) {
                throw new InvalidTransition($task->status->value, 'The task can be confirmed once the worker reports it done.');
            }

            return $this->complete($task, CompletedBy::Poster);
        }, 3);
    }

    /**
     * The automatic release, timers.auto_release_hours after the proof. Null,
     * with nothing written, unless the task is still waiting for the poster
     * and its time has come, both re-read under the task lock.
     */
    public function autoRelease(Task $task): ?Task
    {
        return DB::transaction(function () use ($task): ?Task {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->first();

            if ($task === null || $task->status !== TaskStatus::ProofSubmitted || $task->auto_release_at === null || $task->auto_release_at->isFuture()) {
                return null;
            }

            return $this->complete($task, CompletedBy::AutoRelease);
        }, 3);
    }

    /**
     * Completion under the caller's task lock, all in one transaction: the
     * status, the pin hiding, the worker's counters, +2 standing to both
     * sides (user_stats rows in ascending user_id, decision 0006), the payout
     * and the system message. The settle:task key makes a second payout
     * impossible even if the status check were bypassed.
     */
    private function complete(Task $task, CompletedBy $by): Task
    {
        $now = now();
        $this->guardedUpdate($task, TaskStatus::ProofSubmitted, [
            'status' => TaskStatus::Completed,
            'completed_at' => $now,
            'completed_by' => $by,
        ]);
        $this->applyCompletionEffects($task, $now);

        $this->wallets->releaseToWorker($task);

        /** @var int $workerId */
        $workerId = $task->worker_id;
        $poster = User::withTrashed()->findOrFail($task->poster_id);
        $worker = User::withTrashed()->findOrFail($workerId);
        $this->chat->system($task, $by === CompletedBy::Poster ? "{$this->nameOf($poster)} confirmed the task." : 'Points were released automatically.');
        $poster->notify(new TaskNotice(NotificationKind::Completed, 'Task completed', "\"{$task->title}\" is complete.", $task->ulid));
        $received = $task->points - $task->fee;
        $worker->notify(new TaskNotice(NotificationKind::Completed, 'Task completed', "You received {$received} points for \"{$task->title}\".", $task->ulid));

        return $task->refresh();
    }

    /**
     * An admin ruling on a disputed task, under the caller's task lock
     * (decision 0008, Q7). Release and split complete it by the admin with
     * the completion effects of a confirm; refund cancels it as
     * dispute_refund with no standing change. The caller moves the points
     * after this, so user_stats rows are locked before the wallets.
     */
    public function settleDispute(Task $task, DisputeOutcome $outcome): Task
    {
        if ($task->status !== TaskStatus::Disputed) {
            throw new InvalidTransition($task->status->value, 'Only a disputed task can be ruled on.');
        }

        $now = now();

        if ($outcome === DisputeOutcome::RefundPoster) {
            $this->guardedUpdate($task, TaskStatus::Disputed, [
                'status' => TaskStatus::Cancelled,
                'cancel_reason' => TaskCancelReason::DisputeRefund,
                'cancelled_at' => $now,
                'cancel_requested_by' => null,
                'cancel_requested_at' => null,
            ]);
            TaskLocation::query()->whereKey($task->id)->update(['hidden_at' => $now, 'updated_at' => $now]);

            return $task->refresh();
        }

        if ($task->worker_id === null) {
            throw new InvalidTransition($task->status->value, 'The task has no worker to pay; only a refund is possible.');
        }

        $this->guardedUpdate($task, TaskStatus::Disputed, [
            'status' => TaskStatus::Completed,
            'completed_at' => $now,
            'completed_by' => CompletedBy::Admin,
        ]);
        $this->applyCompletionEffects($task, $now);

        return $task->refresh();
    }

    private function applyCompletionEffects(Task $task, Carbon $now): void
    {
        TaskLocation::query()->whereKey($task->id)->update([
            'hidden_at' => $now->copy()->addDays((int) Settings::get('timers.pin_hide_days')),
            'updated_at' => $now,
        ]);

        /** @var int $workerId */
        $workerId = $task->worker_id;
        $parties = [$task->poster_id, $workerId];
        sort($parties);

        foreach ($parties as $userId) {
            if ($userId === $workerId) {
                UserStats::query()->whereKey($userId)->update(['tasks_done' => DB::raw('tasks_done + 1'), 'last_completed_at' => $now, 'updated_at' => $now]);
            }

            $this->standing->reward($userId);
        }

        DB::statement(
            'INSERT INTO user_category_stats (user_id, category_id, completed_count) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE completed_count = completed_count + 1',
            [$workerId, $task->category_id],
        );
    }

    /**
     * Owner rules (decision 0005, 2026-10-29): only applicants still waiting
     * (pending or not selected) with an active account count. The cancel is
     * free when each of them is within the grace, counted from their apply or
     * the last reopen, whichever is later, unless the poster starred or asked
     * one of them.
     *
     * @param  Collection<int, Application>  $applications
     */
    private function cancelCostsStanding(Task $task, Collection $applications, Carbon $now): bool
    {
        $waiting = $applications->filter(fn (Application $a) => in_array($a->status, [ApplicationStatus::Pending, ApplicationStatus::NotSelected], true));
        $active = User::query()->whereIn('id', $waiting->pluck('worker_id'))->where('status', UserStatus::Active)->pluck('id')->all();
        $counted = $waiting->filter(fn (Application $a) => in_array($a->worker_id, $active, true));

        if ($counted->isEmpty()) {
            return false;
        }

        if ($counted->contains(fn (Application $a) => $a->shortlisted || $a->poster_questions > 0)) {
            return true;
        }

        $graceStart = $now->copy()->subMinutes(self::CANCEL_GRACE_MINUTES);

        return $counted->contains(function (Application $a) use ($task, $graceStart): bool {
            $since = $task->reopened_at !== null && ($a->created_at === null || $task->reopened_at->greaterThan($a->created_at)) ? $task->reopened_at : $a->created_at;

            return $since === null || $since->lessThanOrEqualTo($graceStart);
        });
    }

    /**
     * UPDATE ... WHERE status = ? AND version = ?, bumping version. Under the
     * task row lock it can't miss, so a miss is a bug.
     *
     * @param  array<string, mixed>  $values
     */
    public function guardedUpdate(Task $task, TaskStatus $from, array $values): void
    {
        $updated = Task::query()->whereKey($task->id)->where('status', $from)->where('version', $task->version)
            ->update($values + ['version' => $task->version + 1, 'updated_at' => now()]);

        if ($updated !== 1) {
            throw new LogicException('The locked task changed under the lock.');
        }
    }

    /**
     * The check-in point, its distance to the exact pin in whole metres, and
     * whether it flags the task: farther than location.checkin_flag_m, or no
     * location sent (decision 0006).
     *
     * @param  array{lat: float|int|string, lng: float|int|string}|null  $checkin
     * @return array{0: Point|null, 1: int|null, 2: bool}
     */
    private function checkin(TaskLocation $location, ?array $checkin): array
    {
        if ($checkin === null) {
            return [null, null, true];
        }

        $point = new Point((float) $checkin['lat'], (float) $checkin['lng'], 4326);
        $distance = (int) round(Geo::distance($location->location, $point));

        return [$point, $distance, $distance > (int) Settings::get('location.checkin_flag_m')];
    }

    /**
     * Work photos are re-encoded without EXIF and written before the
     * transaction; the caller deletes them when it fails or keeps none.
     *
     * @param  list<UploadedFile>  $files
     * @return list<string>
     */
    private function storeWorkPhotos(Task $task, string $folder, string $field, array $files): array
    {
        $paths = [];

        try {
            foreach ($files as $i => $file) {
                $path = "proofs/{$task->ulid}/{$folder}/".Str::random(40).'.jpg';

                if (! Storage::disk(self::WORK_DISK)->put($path, JpegImage::reencode($file, "{$field}.{$i}", self::PHOTO_MAX_SIDE))) {
                    throw new RuntimeException('The photo could not be stored.');
                }

                $paths[] = $path;
            }
        } catch (Throwable $e) {
            $this->deleteWorkPhotos($paths);

            throw $e;
        }

        return $paths;
    }

    /**
     * @param  list<string>  $paths
     */
    private function insertWorkPhotos(Task $task, TaskPhotoKind $kind, array $paths): void
    {
        foreach ($paths as $sort => $path) {
            (new TaskPhoto)->forceFill(['task_id' => $task->id, 'kind' => $kind, 'path' => $path, 'sort' => $sort])->save();
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteWorkPhotos(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::WORK_DISK)->delete($paths);
        }
    }

    private function nameOf(User $user): string
    {
        return $user->display_name ?? 'Your neighbor';
    }

    /**
     * Store one task photo, re-encoded without EXIF, under tasks/{ulid}/ with a
     * random name. The limit and status are checked before the file is written
     * and again under the task row lock; a failed insert deletes the file.
     */
    public function addPhoto(Task $task, UploadedFile $photo): TaskPhoto
    {
        $this->ensureMayAddPhoto($task);

        $jpeg = JpegImage::reencode($photo, 'photo', self::PHOTO_MAX_SIDE);
        $path = "tasks/{$task->ulid}/".Str::random(40).'.jpg';

        if (! Storage::disk(self::PHOTO_DISK)->put($path, $jpeg)) {
            throw new RuntimeException('The photo could not be stored.');
        }

        try {
            return DB::transaction(function () use ($task, $path): TaskPhoto {
                $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
                $taken = $this->ensureMayAddPhoto($task);

                $photo = (new TaskPhoto)->forceFill([
                    'task_id' => $task->id,
                    'kind' => TaskPhotoKind::Task,
                    'path' => $path,
                    'sort' => min(array_diff(range(0, count($taken)), $taken)),
                ]);
                $photo->save();

                return $photo;
            }, 3);
        } catch (Throwable $e) {
            Storage::disk(self::PHOTO_DISK)->delete($path);

            throw $e;
        }
    }

    /**
     * @return list<int> the sort numbers already taken
     */
    private function ensureMayAddPhoto(Task $task): array
    {
        if ($task->status !== TaskStatus::Open) {
            throw new InvalidTransition($task->status->value, 'Photos can only be added while the task is open.');
        }

        $max = (int) Settings::get('limits.max_task_photos');
        $taken = TaskPhoto::query()->where('task_id', $task->id)->where('kind', TaskPhotoKind::Task)->pluck('sort')->map(fn ($sort) => (int) $sort)->all();

        if (count($taken) >= $max) {
            throw new LimitReached('max_task_photos', $max);
        }

        return $taken;
    }

    private function ensureMayPost(User $poster): void
    {
        if ($poster->status === UserStatus::Suspended) {
            throw new AccountSuspended;
        }

        if ($poster->status !== UserStatus::Active) {
            throw new AccountClosed;
        }

        if ($poster->tier === Tier::PhoneVerified) {
            throw new TierTooLow('Complete your profile before posting a task.');
        }

        if (($reason = $poster->postBlockedReason()) !== null) {
            throw new AccountReviewPending($reason);
        }
    }

    private function ensurePointsAllowed(User $poster, int $points): void
    {
        $min = (int) Settings::get('limits.task_min');

        if ($points < $min) {
            throw ValidationException::withMessages(['points' => "Offer at least {$min} points."]);
        }

        $max = $this->maxPoints($poster);

        if ($points > $max) {
            throw new PointsOverTierLimit($max);
        }
    }

    private function ensureDeadlineAllowed(Carbon $deadline): void
    {
        $minMinutes = (int) Settings::get('limits.task_deadline_min_minutes');
        $maxDays = (int) Settings::get('limits.task_deadline_max_days');

        if ($deadline->lessThan(now()->addMinutes($minMinutes)) || $deadline->greaterThan(now()->addDays($maxDays))) {
            throw ValidationException::withMessages(['deadline_at' => "The deadline must be at least {$minMinutes} minutes and at most {$maxDays} days from now."]);
        }
    }

    private function ensureOpenTaskSlot(User $poster): void
    {
        $max = (int) Settings::get('limits.max_open_tasks_per_user');
        $open = Task::query()->where('poster_id', $poster->id)->where('status', TaskStatus::Open)->lockForUpdate()->count();

        if ($open >= $max) {
            throw new LimitReached('max_open_tasks_per_user', $max, "You already have {$max} open tasks.");
        }
    }

    /**
     * The poster's nearest anchor task, soft-deleted ones included, whose exact
     * pin is within REUSE_RADIUS_M of $pin. Its public point (and barangay, when
     * it still contains the pin) is reused, so the public point is fixed per
     * poster and location. Only anchors match, so reuse never chains (decision 0004).
     */
    private function anchorNear(User $poster, Point $pin): ?Task
    {
        return Task::withTrashed()
            ->select('tasks.*')
            ->selectRaw("ST_Distance_Sphere(task_locations.location, ST_GeomFromText(?, 4326, 'axis-order=long-lat'), ?) AS anchor_distance_m", [$pin->toWkt(), Geo::EARTH_RADIUS_M])
            ->join('task_locations', 'task_locations.task_id', '=', 'tasks.id')
            ->where('tasks.poster_id', $poster->id)
            ->where('tasks.approx_anchor', true)
            ->havingRaw('anchor_distance_m <= ?', [self::REUSE_RADIUS_M])
            ->orderBy('anchor_distance_m')
            ->orderByDesc('tasks.id')
            ->with('barangay')
            ->first();
    }

    /**
     * The public point, drawn once with a secure source and stored for good.
     */
    private function approximate(Point $pin): Point
    {
        return Geo::approximate($pin, (int) Settings::get('location.approx_offset_min_m'), (int) Settings::get('location.approx_offset_max_m'));
    }
}

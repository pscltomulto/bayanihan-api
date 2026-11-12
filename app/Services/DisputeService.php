<?php

namespace App\Services;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Enums\DisputeOutcome;
use App\Enums\DisputeReason;
use App\Enums\DisputeStatus;
use App\Enums\NotificationKind;
use App\Enums\TaskStatus;
use App\Exceptions\Domain\ContentBlocked;
use App\Exceptions\Domain\DisputeNotReady;
use App\Exceptions\Domain\DisputeResolved;
use App\Exceptions\Domain\DisputeWindowClosed;
use App\Exceptions\Domain\InvalidSplit;
use App\Exceptions\Domain\InvalidTransition;
use App\Exceptions\Domain\StatementAlreadyGiven;
use App\Mail\OverdueDisputesDigest;
use App\Models\AdminUser;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskNotice;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Support\JpegImage;
use App\Support\Settings;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * The poster's "Report a Problem" (decision 0007 Q5–Q10). A dispute freezes the
 * task in disputed with the escrow still locked until staff rule on it
 * (decision 0008, Q7, Q8). Lock order: task → dispute (the order
 * WalletService::splitDispute uses) → user_stats (ascending) → wallets.
 * A ruling also writes task_locations after the dispute, against the global
 * order; that is safe because every writer of a task's location, dispute or
 * chat locks the task row first, so the task row lock serialises everything
 * taken after it.
 * Evidence photos are re-encoded and written before the transaction and
 * deleted when it fails or keeps none of them.
 */
class DisputeService
{
    public const STATEMENT_MAX = 1000;

    public function __construct(
        private readonly ModerationFilter $moderation,
        private readonly ContactMasker $masker,
        private readonly ChatService $chat,
        private readonly TaskService $tasks,
        private readonly WalletService $wallets,
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
    ) {}

    /**
     * Open a dispute on an assigned, started or proof-submitted task. A
     * repeat by the same poster answers the open dispute (wasRecentlyCreated
     * false) and keeps none of the new photos.
     *
     * @param  list<UploadedFile>  $photos
     */
    public function open(User $poster, Task $task, DisputeReason $reason, string $statement, array $photos): Dispute
    {
        $paths = $this->storePhotos($task, $photos);

        try {
            $dispute = DB::transaction(function () use ($poster, $task, $reason, $statement, $paths): Dispute {
                $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

                if ($task->status === TaskStatus::Disputed) {
                    $open = Dispute::query()->where('task_id', $task->id)->where('status', '!=', DisputeStatus::Resolved)->first();

                    if ($open !== null && $open->opened_by === $poster->id) {
                        return $open;
                    }
                }

                if (! in_array($task->status, [TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::ProofSubmitted], true) || $task->poster_id !== $poster->id) {
                    throw new InvalidTransition($task->status->value, 'A problem can be reported once a worker is picked and until the task is complete.');
                }

                if ($task->status === TaskStatus::ProofSubmitted && $task->auto_release_at !== null && ! now()->lessThan($task->auto_release_at)) {
                    throw new DisputeWindowClosed($task->auto_release_at->utc()->toIso8601ZuluString());
                }

                $masked = $this->checkedStatement($statement);
                $now = now();
                $this->tasks->guardedUpdate($task, $task->status, [
                    'status' => TaskStatus::Disputed,
                    'auto_release_at' => null,
                    'cancel_requested_by' => null,
                    'cancel_requested_at' => null,
                ]);

                $dispute = (new Dispute)->forceFill([
                    'task_id' => $task->id,
                    'opened_by' => $poster->id,
                    'reason' => $reason,
                    'statement_poster' => $masked,
                    'status' => DisputeStatus::AwaitingResponse,
                    'response_due_at' => $now->copy()->addHours((int) Settings::get('timers.dispute_response_hours')),
                    'decision_due_at' => $now->copy()->addHours((int) Settings::get('timers.dispute_hours')),
                ]);
                $dispute->save();
                $this->insertEvidence($dispute, $poster, $paths);

                DB::table('user_stats')->where('user_id', $poster->id)->update(['disputes_opened' => DB::raw('disputes_opened + 1'), 'updated_at' => $now]);

                $name = $poster->display_name ?? 'Your neighbor';
                $due = $dispute->response_due_at->copy()->setTimezone((string) config('app.display_timezone'))->format('M j, g:i A');
                $this->chat->system($task, "{$name} reported a problem. The points stay on hold until Bayanihan reviews it.");
                /** @var int $workerId */
                $workerId = $task->worker_id;
                User::withTrashed()->findOrFail($workerId)->notify(new TaskNotice(
                    NotificationKind::DisputeOpened, 'Problem reported', "{$name} reported a problem with \"{$task->title}\". Add your side by {$due}.", $task->ulid,
                ));

                return $dispute;
            }, 3);
        } catch (Throwable $e) {
            $this->deletePhotos($paths);

            throw $e;
        }

        if (! $dispute->wasRecentlyCreated) {
            $this->deletePhotos($paths);
        }

        return $dispute;
    }

    /**
     * The caller's one statement on an unresolved dispute, with optional
     * photos. Once the side that did not open it has filed, the dispute is
     * open for the admin (decision 0007 Q8); a late statement is still taken.
     *
     * @param  list<UploadedFile>  $photos
     */
    public function addStatement(User $user, Dispute $dispute, string $statement, array $photos): Dispute
    {
        return $this->withPhotos($dispute, $photos, function (Dispute $dispute, Task $task, array $paths) use ($user, $statement): void {
            $column = $user->id === $task->poster_id ? 'statement_poster' : 'statement_worker';

            if ($dispute->getAttribute($column) !== null) {
                throw new StatementAlreadyGiven;
            }

            $masked = $this->checkedStatement($statement);
            $this->ensurePhotoRoom($dispute, $user, count($paths));
            $dispute->forceFill([
                $column => $masked,
                'status' => $dispute->status === DisputeStatus::AwaitingResponse && $user->id !== $dispute->opened_by ? DisputeStatus::Open : $dispute->status,
            ])->save();
            $this->insertEvidence($dispute, $user, $paths);
        });
    }

    /**
     * More photos from one side while the dispute is unresolved, at most
     * limits.max_dispute_photos per side, counted under the dispute lock.
     *
     * @param  list<UploadedFile>  $photos
     */
    public function addEvidence(User $user, Dispute $dispute, array $photos): Dispute
    {
        return $this->withPhotos($dispute, $photos, function (Dispute $dispute, Task $task, array $paths) use ($user): void {
            $this->ensurePhotoRoom($dispute, $user, count($paths));
            $this->insertEvidence($dispute, $user, $paths);
        });
    }

    /**
     * A staff ruling, in one transaction with its payout and its admin log.
     * A repeat of the same ruling by the same staff member answers the
     * resolved dispute and writes nothing; any other ruling on a resolved
     * dispute is refused.
     *
     * @throws AuthorizationException
     */
    public function resolve(AdminUser $staff, Dispute $dispute, DisputeOutcome $outcome, ?int $workerShare, string $note, ?string $internalReason = null): Dispute
    {
        return DB::transaction(function () use ($staff, $dispute, $outcome, $workerShare, $note, $internalReason): Dispute {
            $this->gate->authorize($staff, AdminAbility::DisputesResolve);
            $this->gate->assertNotSelf($staff, $dispute);

            if ($this->moderation->check(['note' => $note])->action === ModerationResult::BLOCK) {
                throw new ContentBlocked(['note']);
            }

            $task = Task::query()->whereKey($dispute->task_id)->lockForUpdate()->firstOrFail();
            $dispute = Dispute::query()->whereKey($dispute->id)->lockForUpdate()->firstOrFail();
            $share = $outcome === DisputeOutcome::Split ? $workerShare : null;

            if ($dispute->status === DisputeStatus::Resolved) {
                if ($dispute->admin_user_id === $staff->id && $dispute->outcome === $outcome && $dispute->worker_share === $share) {
                    return $dispute;
                }

                throw new DisputeResolved;
            }

            if ($dispute->status === DisputeStatus::AwaitingResponse && now()->lessThan($dispute->response_due_at)) {
                throw new DisputeNotReady($dispute->response_due_at->utc()->toIso8601ZuluString());
            }

            if ($outcome === DisputeOutcome::Split && ($share === null || $share < 1 || $share >= $task->points)) {
                throw new InvalidSplit;
            }

            $statusBefore = $dispute->status;
            $task = $this->tasks->settleDispute($task, $outcome);
            $loser = match ($outcome) {
                DisputeOutcome::ReleaseWorker => $task->poster_id,
                DisputeOutcome::RefundPoster => $task->worker_id,
                DisputeOutcome::Split => null,
            };

            if ($loser !== null) {
                DB::table('user_stats')->where('user_id', $loser)->update(['disputes_lost' => DB::raw('disputes_lost + 1'), 'updated_at' => now()]);
            }

            match ($outcome) {
                DisputeOutcome::ReleaseWorker => $this->wallets->releaseToWorker($task),
                DisputeOutcome::RefundPoster => $this->wallets->refundPoster($task),
                DisputeOutcome::Split => $this->wallets->splitDispute($dispute, (int) $share),
            };

            $dispute->forceFill([
                'status' => DisputeStatus::Resolved,
                'outcome' => $outcome,
                'worker_share' => $share,
                'admin_user_id' => $staff->id,
                'admin_note' => $note,
                'resolved_at' => now(),
            ])->save();

            $ruling = match ($outcome) {
                DisputeOutcome::ReleaseWorker => 'the points go to the worker',
                DisputeOutcome::RefundPoster => 'the points go back to the poster',
                DisputeOutcome::Split => "{$share} points go to the worker and ".($task->points - (int) $share).' go back to the poster',
            };

            if ($task->worker_id !== null) {
                $this->chat->system($task, "Bayanihan resolved the dispute: {$ruling}.");
            }

            $this->logger->write(
                $staff,
                AdminAction::DisputeResolve,
                $dispute,
                $internalReason ?? "Dispute ruled: {$outcome->value}",
                ['status' => $statusBefore->value],
                array_filter(['status' => DisputeStatus::Resolved->value, 'outcome' => $outcome->value, 'worker_share' => $share], fn ($value) => $value !== null),
                $share ?? $task->points,
            );

            $notice = new TaskNotice(NotificationKind::DisputeResolved, 'Dispute resolved', "Bayanihan ruled on \"{$task->title}\": {$ruling}. {$note}", $task->ulid);
            User::withTrashed()->whereIn('id', array_filter([$task->poster_id, $task->worker_id]))->get()->each->notify($notice);

            return $dispute;
        }, 3);
    }

    /**
     * The hourly SLA alert (decision 0008, Q20): one digest to every active
     * owner and admin listing the unresolved disputes newly past
     * decision_due_at, plus those still awaiting a response past
     * response_due_at. Each dispute is claimed by a conditional UPDATE on a
     * null sla_alerted_at, so a dispute is mailed once even if two runs
     * overlap; response-overdue ones are only listed, never stamped, so they
     * ride along with a digest and never send one alone. Each recipient's
     * mail is its own queued job, retried on its own, so the claim stands
     * once the mails are queued; with no recipient nothing is claimed, and if
     * queueing any mail fails the claim is released for the next run (a
     * recipient already queued then gets the digest twice).
     * Returns the number of disputes alerted.
     */
    public function alertOverdue(): int
    {
        $now = now();
        $recipients = AdminUser::query()
            ->where('active', true)
            ->whereIn('role', [AdminRole::Owner->value, AdminRole::Admin->value])
            ->orderBy('id')
            ->get();

        if ($recipients->isEmpty()) {
            return 0;
        }

        $unresolved = [DisputeStatus::Open->value, DisputeStatus::AwaitingResponse->value];
        $rows = fn () => DB::table('disputes')
            ->join('tasks', 'tasks.id', '=', 'disputes.task_id')
            ->select('disputes.id', 'disputes.ulid', 'tasks.title');

        $claimed = $rows()
            ->addSelect('disputes.decision_due_at as due')
            ->whereIn('disputes.status', $unresolved)
            ->where('disputes.decision_due_at', '<', $now)
            ->whereNull('disputes.sla_alerted_at')
            ->orderBy('disputes.decision_due_at')->orderBy('disputes.id')
            ->get()
            ->filter(fn (object $row) => DB::table('disputes')->where('id', $row->id)->whereNull('sla_alerted_at')->update(['sla_alerted_at' => $now]) === 1)
            ->values();

        if ($claimed->isEmpty()) {
            return 0;
        }

        $responseOverdue = $rows()
            ->addSelect('disputes.response_due_at as due')
            ->where('disputes.status', DisputeStatus::AwaitingResponse->value)
            ->where('disputes.response_due_at', '<', $now)
            ->whereNotIn('disputes.id', $claimed->pluck('id'))
            ->orderBy('disputes.response_due_at')->orderBy('disputes.id')
            ->get();

        $timezone = (string) config('app.display_timezone');
        $digest = fn (Collection $rows) => $rows->map(fn (object $row) => [
            'title' => (string) $row->title,
            'ulid' => (string) $row->ulid,
            'due' => Carbon::parse((string) $row->due, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i'),
        ])->values()->all();
        $mail = new OverdueDisputesDigest($digest($claimed), $digest($responseOverdue));

        try {
            $recipients->each(fn (AdminUser $staff) => Mail::to($staff)->queue(clone $mail));
        } catch (Throwable $e) {
            try {
                DB::table('disputes')->whereIn('id', $claimed->pluck('id'))->where('sla_alerted_at', $now)->update(['sla_alerted_at' => null]);
            } catch (Throwable $release) {
                report($release);
            }

            throw $e;
        }

        return $claimed->count();
    }

    /**
     * @param  list<UploadedFile>  $photos
     * @param  Closure(Dispute, Task, list<string>): void  $change
     */
    private function withPhotos(Dispute $dispute, array $photos, Closure $change): Dispute
    {
        $task = Task::query()->findOrFail($dispute->task_id);
        $paths = $this->storePhotos($task, $photos);

        try {
            DB::transaction(function () use ($dispute, $paths, $change): void {
                $task = Task::query()->whereKey($dispute->task_id)->lockForUpdate()->firstOrFail();
                $dispute = Dispute::query()->whereKey($dispute->id)->lockForUpdate()->firstOrFail();

                if ($dispute->status === DisputeStatus::Resolved) {
                    throw new DisputeResolved;
                }

                $change($dispute, $task, $paths);
            }, 3);
        } catch (Throwable $e) {
            $this->deletePhotos($paths);

            throw $e;
        }

        return Dispute::query()->findOrFail($dispute->id);
    }

    private function ensurePhotoRoom(Dispute $dispute, User $user, int $adding): void
    {
        $max = (int) Settings::get('limits.max_dispute_photos');
        $stored = DisputeEvidence::query()->where('dispute_id', $dispute->id)->where('user_id', $user->id)->count();

        if ($stored + $adding > $max) {
            throw ValidationException::withMessages(['photos' => "Each side can add at most {$max} photos; you have {$stored}."]);
        }
    }

    private function checkedStatement(string $statement): string
    {
        if ($this->moderation->check(['statement' => $statement])->action === ModerationResult::BLOCK) {
            throw new ContentBlocked(['statement']);
        }

        return mb_substr($this->masker->mask($statement), 0, self::STATEMENT_MAX);
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return list<string>
     */
    private function storePhotos(Task $task, array $files): array
    {
        $paths = [];

        try {
            foreach ($files as $i => $file) {
                $path = "proofs/disputes/{$task->ulid}/".Str::random(40).'.jpg';

                if (! Storage::disk(TaskService::WORK_DISK)->put($path, JpegImage::reencode($file, "photos.{$i}", TaskService::PHOTO_MAX_SIDE))) {
                    throw new RuntimeException('The photo could not be stored.');
                }

                $paths[] = $path;
            }
        } catch (Throwable $e) {
            $this->deletePhotos($paths);

            throw $e;
        }

        return $paths;
    }

    /**
     * @param  list<string>  $paths
     */
    private function insertEvidence(Dispute $dispute, User $user, array $paths): void
    {
        foreach ($paths as $path) {
            (new DisputeEvidence)->forceFill(['dispute_id' => $dispute->id, 'user_id' => $user->id, 'path' => $path])->save();
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function deletePhotos(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(TaskService::WORK_DISK)->delete($paths);
        }
    }
}

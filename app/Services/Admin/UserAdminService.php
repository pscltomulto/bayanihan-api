<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\ApplicationStatus;
use App\Enums\NotificationKind;
use App\Enums\ReportAction;
use App\Enums\TaskStatus;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Enums\VerificationStatus;
use App\Exceptions\Domain\AccountClosed;
use App\Exceptions\Domain\InvalidTransition;
use App\Models\AdminUser;
use App\Models\Application;
use App\Models\ChatMessage;
use App\Models\Rating;
use App\Models\Task;
use App\Models\User;
use App\Models\Verification;
use App\Notifications\AccountNotice;
use App\Services\ApplicationService;
use App\Services\CashOutService;
use App\Services\ReportService;
use App\Services\TaskService;
use Illuminate\Support\Facades\DB;

/**
 * Staff actions on an app user (decision 0008, Q10–Q13, Q16). Each is one
 * transaction: role and self-action checks, the users row locked first,
 * ACCOUNT_CLOSED on a closed or deleted account, the state check, the change
 * and one admin log. A warn or suspend taken from a report page also closes
 * that target's open reports about the user.
 */
class UserAdminService
{
    public const WARNING_MAX = 300;

    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
        private readonly TaskService $tasks,
        private readonly ApplicationService $applications,
        private readonly ModerationService $moderation,
        private readonly FraudService $fraud,
        private readonly CashOutService $cashOuts,
    ) {}

    /**
     * @param  array{type: string, ulid: string}|null  $report
     */
    public function warn(AdminUser $staff, User $user, string $message, ?array $report = null): User
    {
        return DB::transaction(function () use ($staff, $user, $message, $report): User {
            $user = $this->lockUser($staff, AdminAbility::UsersWarn, $user);

            $this->closeReports($staff, $user, $report, ReportAction::Warned);
            $this->logger->write($staff, AdminAction::UserWarn, $user, $message);
            $user->notify(new AccountNotice(NotificationKind::AccountWarning, 'A warning from Bayanihan', $message));

            return $user;
        }, 3);
    }

    /**
     * Q11: the user's open tasks are cancelled as admin_removed with a full
     * refund and their pending applications withdrawn; assigned and later
     * tasks stay for staff to handle one by one.
     *
     * A suspension taken from an open fraud flag naming the user marks it actioned.
     *
     * @param  array{type: string, ulid: string}|null  $report
     */
    public function suspend(AdminUser $staff, User $user, string $reason, ?array $report = null, ?string $fraudFlag = null): User
    {
        return DB::transaction(function () use ($staff, $user, $reason, $report, $fraudFlag): User {
            $user = $this->lockUser($staff, AdminAbility::UsersSuspend, $user);

            if ($user->status !== UserStatus::Active) {
                throw new InvalidTransition($user->status->value, 'Only an active account can be suspended.');
            }

            $openTasks = Task::query()->where('poster_id', $user->id)->where('status', TaskStatus::Open)->orderBy('id')->pluck('id');
            $pending = Application::query()->where('worker_id', $user->id)->where('status', ApplicationStatus::Pending)->orderBy('id')->get();
            $taskIds = $openTasks->merge($pending->pluck('task_id'))->unique()->sort()->values();
            $lockedTasks = Task::query()->whereKey($taskIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            Application::query()->whereIn('task_id', $taskIds)->orderBy('id')->lockForUpdate()->get();

            $this->closeReports($staff, $user, $report, ReportAction::Suspended);
            $flag = $this->fraud->actionFlag($staff, $user, $fraudFlag);

            $removed = 0;
            foreach ($openTasks as $taskId) {
                if ($lockedTasks->get($taskId)?->status === TaskStatus::Open) {
                    $this->tasks->removeOpen($lockedTasks->get($taskId));
                    $removed++;
                }
            }

            $withdrawn = 0;
            foreach ($pending as $application) {
                if ($application->fresh()?->status === ApplicationStatus::Pending) {
                    $this->applications->withdraw($user, $application);
                    $withdrawn++;
                }
            }

            $user->forceFill(['status' => UserStatus::Suspended, 'suspended_reason' => $reason])->save();
            $this->logger->write($staff, AdminAction::UserSuspend, $user, $reason,
                ['status' => UserStatus::Active->value],
                ['status' => UserStatus::Suspended->value, 'tasks_removed' => $removed, 'applications_withdrawn' => $withdrawn] + ($flag === null ? [] : ['fraud_flag' => $flag->ulid]),
            );

            return $user;
        }, 3);
    }

    /**
     * Also releases the cash-outs held because of the suspension and queues
     * their payouts after commit.
     */
    public function reinstate(AdminUser $staff, User $user, string $reason): User
    {
        [$user, $released] = DB::transaction(function () use ($staff, $user, $reason): array {
            $user = $this->lockUser($staff, AdminAbility::UsersSuspend, $user);

            if ($user->status !== UserStatus::Suspended) {
                throw new InvalidTransition($user->status->value, 'Only a suspended account can be reinstated.');
            }

            $user->forceFill(['status' => UserStatus::Active, 'suspended_reason' => null])->save();
            $released = $this->cashOuts->releaseHeld($user, CashOutService::HELD_SUSPENDED);
            $this->logger->write($staff, AdminAction::UserReinstate, $user, $reason,
                ['status' => UserStatus::Suspended->value],
                ['status' => UserStatus::Active->value, 'cash_outs_released' => $released->count()],
            );

            return [$user, $released];
        }, 3);

        $this->cashOuts->dispatch($released);

        return $user;
    }

    /**
     * Q12: 2 → 1 only. The approved verification row and the legal name and
     * birth date stay until the next review.
     */
    public function resetTier(AdminUser $staff, User $user, string $reason): User
    {
        return DB::transaction(function () use ($staff, $user, $reason): User {
            $user = $this->lockUser($staff, AdminAbility::UsersResetTier, $user);

            if ($user->tier !== Tier::IdVerified) {
                throw new InvalidTransition((string) $user->tier->value, 'Only an ID-verified (tier 2) account can be reset to tier 1.');
            }

            $approved = Verification::query()->where('user_id', $user->id)->where('status', VerificationStatus::Approved)->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('id');
            Verification::query()->whereKey($approved->all())->update(['revoked_at' => now(), 'updated_at' => now()]);

            $user->forceFill(['tier' => Tier::ProfileComplete])->save();
            $this->logger->write($staff, AdminAction::UserTierReset, $user, $reason, ['tier' => Tier::IdVerified->value], ['tier' => Tier::ProfileComplete->value]);

            return $user;
        }, 3);
    }

    public function addNote(AdminUser $staff, User $user, string $note): User
    {
        return DB::transaction(function () use ($staff, $user, $note): User {
            $user = $this->lockUser($staff, AdminAbility::UsersNote, $user);
            $this->logger->write($staff, AdminAction::UserNote, $user, $note);

            return $user;
        }, 3);
    }

    private function lockUser(AdminUser $staff, AdminAbility $ability, User $user): User
    {
        $this->gate->authorize($staff, $ability);
        $user = User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $this->gate->assertNotSelf($staff, $user);

        if ($user->trashed() || $user->status === UserStatus::Closed || $user->isPlatform()) {
            throw new AccountClosed('This account is closed and can only be viewed.');
        }

        return $user;
    }

    /**
     * @param  array{type: string, ulid: string}|null  $report
     */
    private function closeReports(AdminUser $staff, User $user, ?array $report, ReportAction $action): void
    {
        if ($report === null || ! in_array($report['type'], ReportService::TYPES, true)) {
            return;
        }

        $targetId = match ($report['type']) {
            'task' => Task::withTrashed()->where('ulid', $report['ulid'])->value('id'),
            'user' => User::withTrashed()->where('ulid', $report['ulid'])->value('id'),
            'chat_message' => ChatMessage::query()->where('ulid', $report['ulid'])->value('id'),
            default => Rating::query()->where('ulid', $report['ulid'])->value('id'),
        };

        if ($targetId !== null) {
            $this->moderation->closeReports($staff, $report['type'], (int) $targetId, $user->id, $action);
        }
    }
}

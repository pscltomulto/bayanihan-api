<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminRole;
use App\Enums\DisputeStatus;
use App\Enums\ReportStatus;
use App\Exceptions\Domain\AdminSelfAction;
use App\Models\AdminUser;
use App\Models\ChatMessage;
use App\Models\Dispute;
use App\Models\FraudFlag;
use App\Models\Rating;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may do what in the console (decision 0008): the role matrix for an
 * active staff member with confirmed 2FA, and the self-action guard that
 * keeps every role, the owner included, off their linked account's things.
 */
class AdminGate
{
    public const CHAT_DAYS_AFTER_RULING = 30;

    public function allows(AdminUser $staff, AdminAbility $ability): bool
    {
        return $staff->active && $staff->hasConfirmedTwoFactor() && $staff->role->can($ability);
    }

    /**
     * @throws AuthorizationException
     */
    public function authorize(AdminUser $staff, AdminAbility $ability): void
    {
        if (! $this->allows($staff, $ability)) {
            throw new AuthorizationException;
        }
    }

    public function isSelf(AdminUser $staff, User|Task|Dispute|Report|Verification|FraudFlag $subject): bool
    {
        return $staff->linked_user_id !== null && in_array((int) $staff->linked_user_id, array_map('intval', $this->partiesOf($subject)), true);
    }

    /**
     * @throws AdminSelfAction
     */
    public function assertNotSelf(AdminUser $staff, User|Task|Dispute|Report|Verification|FraudFlag $subject): void
    {
        if ($this->isSelf($staff, $subject)) {
            throw new AdminSelfAction;
        }
    }

    /**
     * A party to the task, or the worker of a chat thread on it: a released
     * former worker's thread stays theirs after they stop being a party.
     */
    public function isInChat(AdminUser $staff, Task|ChatMessage $subject): bool
    {
        $task = $subject instanceof ChatMessage ? $subject->task : $subject;

        if ($this->isSelf($staff, $task)) {
            return true;
        }

        if ($staff->linked_user_id === null) {
            return false;
        }

        return $subject instanceof ChatMessage
            ? (int) $subject->worker_id === (int) $staff->linked_user_id
            : ChatMessage::query()->where('task_id', $task->id)->where('worker_id', $staff->linked_user_id)->exists();
    }

    /**
     * The exact pin and landmark reach owners and admins only, never a
     * moderator and never staff linked to a party (owner decision, fix round 1).
     * Not a matrix ability: the matrix has no read-only pin row.
     */
    public function seesExactPin(AdminUser $staff, Task $task): bool
    {
        return in_array($staff->role, [AdminRole::Owner, AdminRole::Admin], true)
            && $staff->active
            && $staff->hasConfirmedTwoFactor()
            && ! $this->isSelf($staff, $task);
    }

    /**
     * Staff read a task's chat only while a dispute or a report on the task
     * or one of its messages is open, or until 30 days after a ruling (Q14).
     */
    public function chatOpen(Task $task): bool
    {
        $disputes = Dispute::query()->where('task_id', $task->id)
            ->where(fn (Builder $query) => $query->where('status', '!=', DisputeStatus::Resolved)
                ->orWhere('resolved_at', '>=', now()->subDays(self::CHAT_DAYS_AFTER_RULING)));

        if ($disputes->exists()) {
            return true;
        }

        return Report::query()
            ->where('status', ReportStatus::Open)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $onTask) => $onTask->where('reportable_type', 'task')->where('reportable_id', $task->id))
                ->orWhere(fn (Builder $onMessage) => $onMessage->where('reportable_type', 'chat_message')
                    ->whereIn('reportable_id', ChatMessage::query()->select('id')->where('task_id', $task->id))))
            ->exists();
    }

    /**
     * @return list<int>
     */
    private function partiesOf(User|Task|Dispute|Report|Verification|FraudFlag $subject): array
    {
        return match (true) {
            $subject instanceof User => [$subject->id],
            $subject instanceof Task => array_values(array_filter([$subject->poster_id, $subject->worker_id])),
            $subject instanceof Dispute => $this->taskParties($subject->task_id),
            $subject instanceof Verification => [$subject->user_id],
            $subject instanceof FraudFlag => $subject->userIds(),
            $subject instanceof Report => array_values(array_filter([$subject->reported_user_id, $subject->reporter_id, ...$this->reportedTaskParties($subject)])),
        };
    }

    /**
     * @return list<int>
     */
    private function reportedTaskParties(Report $report): array
    {
        if ($report->reportable_type === 'chat_message') {
            $message = ChatMessage::query()->whereKey($report->reportable_id)->first(['task_id', 'worker_id']);

            return $message === null ? [] : [...$this->taskParties($message->task_id), $message->worker_id];
        }

        $taskId = match ($report->reportable_type) {
            'task' => $report->reportable_id,
            'rating' => Rating::query()->whereKey($report->reportable_id)->value('task_id'),
            default => null,
        };

        return $taskId === null ? [] : $this->taskParties((int) $taskId);
    }

    /**
     * @return list<int>
     */
    private function taskParties(int $taskId): array
    {
        $task = Task::withTrashed()->find($taskId, ['id', 'poster_id', 'worker_id']);

        return $task === null ? [] : $this->partiesOf($task);
    }
}

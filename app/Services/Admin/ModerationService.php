<?php

namespace App\Services\Admin;

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\ReportAction;
use App\Enums\ReportStatus;
use App\Enums\TaskModeration;
use App\Exceptions\Domain\ReportNotOpen;
use App\Exceptions\Domain\TaskNotModeratable;
use App\Models\AdminUser;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Report outcomes and held tasks (decision 0008, Q9 and Q16). Every action
 * locks the task row before the reports and never bumps tasks.version: the
 * moderation state is not part of the task's lifecycle. Nobody is notified.
 */
class ModerationService
{
    public function __construct(
        private readonly AdminGate $gate,
        private readonly AdminLogger $logger,
    ) {}

    public function dismiss(AdminUser $staff, string $type, Model $target, string $reason): int
    {
        return DB::transaction(function () use ($staff, $type, $target, $reason): int {
            $this->gate->authorize($staff, AdminAbility::ReportsModerate);

            if ($target instanceof Task) {
                $target = Task::withTrashed()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            }

            if ($target instanceof Task || $target instanceof User) {
                $this->gate->assertNotSelf($staff, $target);
            }

            // Dismissing the reports that hid a task would leave it hidden with no cause.
            if ($target instanceof Task && $target->moderation === TaskModeration::Hidden) {
                throw new TaskNotModeratable;
            }

            $reports = $this->openReports($type, (int) $target->getKey());
            $reports->each(fn (Report $report) => $this->gate->assertNotSelf($staff, $report));

            if ($reports->isEmpty()) {
                throw new ReportNotOpen;
            }

            $this->close($staff, $reports, ReportStatus::Dismissed, ReportAction::None);
            $this->logger->write($staff, AdminAction::ReportDismiss, $target, $reason, ['open_reports' => $reports->count()], ['open_reports' => 0]);

            return $reports->count();
        }, 3);
    }

    public function hideTask(AdminUser $staff, Task $task, string $reason): Task
    {
        return $this->hide($staff, $task, $reason, [TaskModeration::Clean, TaskModeration::Held]);
    }

    public function restoreTask(AdminUser $staff, Task $task, string $reason): Task
    {
        return DB::transaction(function () use ($staff, $task, $reason): Task {
            $task = $this->lockTask($staff, $task, [TaskModeration::Hidden]);

            $reports = $this->openReports('task', $task->id);
            $reports->each(fn (Report $report) => $this->gate->assertNotSelf($staff, $report));

            $this->setModeration($task, TaskModeration::Clean);
            $this->close($staff, $reports, ReportStatus::Dismissed, ReportAction::None);
            $this->logger->write($staff, AdminAction::TaskRestore, $task, $reason, ['moderation' => TaskModeration::Hidden->value], ['moderation' => TaskModeration::Clean->value]);

            return $task;
        }, 3);
    }

    public function approveHeld(AdminUser $staff, Task $task, string $reason): Task
    {
        return DB::transaction(function () use ($staff, $task, $reason): Task {
            $task = $this->lockTask($staff, $task, [TaskModeration::Held]);

            $this->setModeration($task, TaskModeration::Clean);
            $this->logger->write($staff, AdminAction::TaskApprove, $task, $reason, ['moderation' => TaskModeration::Held->value], ['moderation' => TaskModeration::Clean->value]);

            return $task;
        }, 3);
    }

    /**
     * Mark the open reports on one target actioned, for a warn or suspend
     * taken from the report page (Q16). Runs in the caller's transaction,
     * after its users and task locks. Only reports naming $reportedUserId
     * are closed, so acting on one user never closes reports about another.
     */
    public function closeReports(AdminUser $staff, string $type, int $targetId, int $reportedUserId, ReportAction $action): int
    {
        $reports = $this->openReports($type, $targetId)->where('reported_user_id', $reportedUserId)->values();
        $reports->each(fn (Report $report) => $this->gate->assertNotSelf($staff, $report));
        $this->close($staff, $reports, ReportStatus::Actioned, $action);

        return $reports->count();
    }

    /**
     * @param  list<TaskModeration>  $from
     */
    private function hide(AdminUser $staff, Task $task, string $reason, array $from): Task
    {
        return DB::transaction(function () use ($staff, $task, $reason, $from): Task {
            $task = $this->lockTask($staff, $task, $from);
            $before = $task->moderation;
            $reports = $this->openReports('task', $task->id);
            $reports->each(fn (Report $report) => $this->gate->assertNotSelf($staff, $report));

            $this->setModeration($task, TaskModeration::Hidden);
            $this->close($staff, $reports, ReportStatus::Actioned, ReportAction::Hidden);
            $this->logger->write($staff, AdminAction::TaskHide, $task, $reason, ['moderation' => $before->value], ['moderation' => TaskModeration::Hidden->value]);

            return $task;
        }, 3);
    }

    /**
     * @param  list<TaskModeration>  $from
     */
    private function lockTask(AdminUser $staff, Task $task, array $from): Task
    {
        $this->gate->authorize($staff, AdminAbility::ReportsModerate);
        $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
        $this->gate->assertNotSelf($staff, $task);

        if (! in_array($task->moderation, $from, true)) {
            throw new TaskNotModeratable;
        }

        return $task;
    }

    private function setModeration(Task $task, TaskModeration $moderation): void
    {
        Task::query()->whereKey($task->id)->update(['moderation' => $moderation, 'updated_at' => now()]);
        $task->moderation = $moderation;
        $task->syncOriginalAttribute('moderation');
    }

    /**
     * @return Collection<int, Report>
     */
    private function openReports(string $type, int $targetId): Collection
    {
        return Report::query()
            ->where('reportable_type', $type)
            ->where('reportable_id', $targetId)
            ->where('status', ReportStatus::Open)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  Collection<int, Report>  $reports
     */
    private function close(AdminUser $staff, Collection $reports, ReportStatus $status, ReportAction $action): void
    {
        if ($reports->isEmpty()) {
            return;
        }

        Report::query()->whereKey($reports->modelKeys())->update([
            'status' => $status,
            'action_taken' => $action,
            'reviewed_by' => $staff->id,
            'reviewed_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

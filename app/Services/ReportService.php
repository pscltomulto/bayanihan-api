<?php

namespace App\Services;

use App\Enums\ChatMessageType;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\TaskModeration;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\ChatMessage;
use App\Models\Rating;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * User reports for the admin queue (decision 0007 Q15–Q17). Nobody is told;
 * the reporter gets only an echo. Lock order for a task report: the task row,
 * then the reported user's user_stats row.
 */
class ReportService
{
    public const TYPES = ['task', 'user', 'chat_message', 'rating'];

    /**
     * File a report, or answer the reporter's earlier one on the same target
     * (created false) without writing anything.
     *
     * @return array{0: Report, 1: bool}
     */
    public function report(User $reporter, string $type, string $target, ReportReason $reason, ?string $details): array
    {
        [$model, $reportedUserId] = $this->resolve($reporter, $type, $target);

        if ($model instanceof Task) {
            return $this->reportTask($reporter, $model, $reportedUserId, $reason, $details);
        }

        $existing = $this->existing($reporter, $type, $model);

        if ($existing !== null) {
            return [$existing, false];
        }

        try {
            $report = DB::transaction(fn (): Report => $this->insert($reporter, $type, $model, $reportedUserId, $reason, $details), 3);
        } catch (UniqueConstraintViolationException) {
            return [$this->existing($reporter, $type, $model) ?? throw new LogicException('The duplicate report vanished.'), false];
        }

        return [$report, true];
    }

    /**
     * @return array{0: Report, 1: bool}
     */
    private function reportTask(User $reporter, Task $task, int $reportedUserId, ReportReason $reason, ?string $details): array
    {
        $visibleBefore = Gate::forUser($reporter)->inspect('view', $task)->allowed();

        return DB::transaction(function () use ($reporter, $task, $reportedUserId, $reason, $details, $visibleBefore): array {
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            // A task the reporter could see when the request began stays reportable (a hide
            // racing the report doesn't refuse it); one they couldn't is re-read under the lock,
            // so a report waiting on a restore lands once the task is visible again.
            if (! $visibleBefore && Gate::forUser($reporter)->inspect('view', $task)->denied()) {
                throw ValidationException::withMessages(['target' => 'The selected target is invalid.']);
            }

            $existing = $this->existing($reporter, 'task', $task);

            if ($existing !== null) {
                return [$existing, false];
            }

            $report = $this->insert($reporter, 'task', $task, $reportedUserId, $reason, $details);
            $values = ['report_count' => DB::raw('report_count + 1')];

            if ($task->moderation !== TaskModeration::Hidden && $this->countedReporters($task) >= (int) Settings::get('limits.report_hide_count')) {
                $values['moderation'] = TaskModeration::Hidden;
            }

            Task::query()->whereKey($task->id)->update($values + ['updated_at' => now()]);

            return [$report, true];
        }, 3);
    }

    private function insert(User $reporter, string $type, Model $target, int $reportedUserId, ReportReason $reason, ?string $details): Report
    {
        $report = (new Report)->forceFill([
            'reporter_id' => $reporter->id,
            'reportable_type' => $type,
            'reportable_id' => $target->getKey(),
            'reported_user_id' => $reportedUserId,
            'reason' => $reason,
            'details' => $details,
            'status' => ReportStatus::Open,
        ]);
        $report->save();
        DB::table('user_stats')->where('user_id', $reportedUserId)->update(['reports_received' => DB::raw('reports_received + 1'), 'updated_at' => now()]);

        return $report->setRelation('reportable', $target);
    }

    private function existing(User $reporter, string $type, Model $target): ?Report
    {
        return Report::query()->where('reporter_id', $reporter->id)->where('reportable_type', $type)->where('reportable_id', $target->getKey())
            ->first()?->setRelation('reportable', $target);
    }

    private function countedReporters(Task $task): int
    {
        return (int) DB::table('reports')->join('users', 'users.id', '=', 'reports.reporter_id')
            ->where('reports.reportable_type', 'task')->where('reports.reportable_id', $task->id)->where('reports.status', ReportStatus::Open->value)
            ->where('users.tier', '>=', Tier::IdVerified->value)->where('users.status', UserStatus::Active->value)
            ->distinct()->count('reports.reporter_id');
    }

    /**
     * The target and the user it names. Unknown and not-allowed targets fail
     * alike, so a report can't probe what exists.
     *
     * @return array{0: Model, 1: int}
     */
    private function resolve(User $reporter, string $type, string $ulid): array
    {
        $resolved = match ($type) {
            'task' => $this->taskTarget($reporter, $ulid),
            'user' => $this->userTarget($reporter, $ulid),
            'chat_message' => $this->messageTarget($reporter, $ulid),
            'rating' => $this->ratingTarget($reporter, $ulid),
            default => null,
        };

        return $resolved ?? throw ValidationException::withMessages(['target' => 'The selected target is invalid.']);
    }

    /**
     * @return array{0: Task, 1: int}|null
     */
    private function taskTarget(User $reporter, string $ulid): ?array
    {
        $task = Task::query()->where('ulid', $ulid)->first();

        if ($task === null || $task->poster_id === $reporter->id) {
            return null;
        }

        return [$task, $task->poster_id];
    }

    /**
     * @return array{0: User, 1: int}|null
     */
    private function userTarget(User $reporter, string $ulid): ?array
    {
        $user = User::query()->visibleToPublic()->where('ulid', $ulid)->first();

        return $user === null || $user->id === $reporter->id ? null : [$user, $user->id];
    }

    /**
     * @return array{0: ChatMessage, 1: int}|null
     */
    private function messageTarget(User $reporter, string $ulid): ?array
    {
        $message = ChatMessage::query()->with('task')->where('ulid', $ulid)->first();

        if ($message === null || $message->type === ChatMessageType::System || $message->sender_id === null || $message->sender_id === $reporter->id) {
            return null;
        }

        $party = $reporter->id === $message->worker_id || $reporter->id === $message->task->poster_id;

        return $party ? [$message, $message->sender_id] : null;
    }

    /**
     * @return array{0: Rating, 1: int}|null
     */
    private function ratingTarget(User $reporter, string $ulid): ?array
    {
        $rating = Rating::query()->where('ulid', $ulid)->where('visible', true)->first();

        return $rating === null || $rating->from_user_id === $reporter->id ? null : [$rating, $rating->from_user_id];
    }
}

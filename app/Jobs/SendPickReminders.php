<?php

namespace App\Jobs;

use App\Enums\NotificationKind;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskNotice;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Nudges the poster of an open task with pending applicants to pick one: once
 * timers.pick_reminder_hours after the first applicant and once
 * timers.deadline_reminder_hours before the deadline. Each reminder has its own
 * stamp and only the run whose stamp changed the row notifies, so a reopen or a
 * concurrent run never sends it twice; the stamps leave version alone. Stamp
 * and notice share a transaction, so a notice that fails before commit leaves
 * the stamp unset for the next run.
 */
class SendPickReminders implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $now = now();

        $this->candidates()
            ->where('first_applicant_at', '<=', $now->copy()->subHours((int) Settings::get('timers.pick_reminder_hours')))
            ->whereNull('pick_reminded_at')
            ->lazyById(100)
            ->each(fn (Task $task) => $this->attempt($task, 'pick_reminded_at', $now, fn () => $this->applicantsText($task)));

        $this->candidates()
            ->whereBetween('deadline_at', [$now, $now->copy()->addHours((int) Settings::get('timers.deadline_reminder_hours'))])
            ->whereNull('deadline_reminded_at')
            ->lazyById(100)
            ->each(fn (Task $task) => $this->attempt($task, 'deadline_reminded_at', $now, fn () => $this->deadlineText($task, $now)));
    }

    /**
     * @return Builder<Task>
     */
    private function candidates(): Builder
    {
        return Task::query()
            ->select(['id', 'ulid', 'poster_id', 'title', 'applicant_count', 'deadline_at'])
            ->where('status', TaskStatus::Open)
            ->where('applicant_count', '>', 0);
    }

    /**
     * @param  callable(): string  $body
     */
    private function attempt(Task $task, string $stamp, Carbon $now, callable $body): void
    {
        try {
            DB::transaction(function () use ($task, $stamp, $now, $body): void {
                $stamped = DB::table('tasks')
                    ->where('id', $task->id)
                    ->where('status', TaskStatus::Open->value)
                    ->where('applicant_count', '>', 0)
                    ->whereNull($stamp)
                    ->update([$stamp => $now]);

                if ($stamped !== 1) {
                    return;
                }

                User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                    NotificationKind::PickReminder,
                    'Pick a worker',
                    $body(),
                    $task->ulid,
                ));
            });
        } catch (Throwable $e) {
            report(new RuntimeException("The {$stamp} reminder of task {$task->id} failed.", 0, $e));
        }
    }

    private function applicantsText(Task $task): string
    {
        $people = $task->applicant_count === 1 ? '1 person' : "{$task->applicant_count} people";

        return "{$people} applied to \"{$task->title}\". Pick one when you're ready.";
    }

    private function deadlineText(Task $task, Carbon $now): string
    {
        /** @var Carbon $deadline */
        $deadline = $task->deadline_at;
        $hours = max(1, (int) ceil($now->diffInMinutes($deadline) / 60));
        $unit = $hours === 1 ? 'hour' : 'hours';

        return "\"{$task->title}\" closes in {$hours} {$unit}. Pick a worker or it will be cancelled and refunded.";
    }
}

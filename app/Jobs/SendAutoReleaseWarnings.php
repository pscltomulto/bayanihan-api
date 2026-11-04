<?php

namespace App\Jobs;

use App\Enums\NotificationKind;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskNotice;
use App\Services\TaskService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Tells the poster once, timers.auto_release_warning_hours before the points
 * release on their own. Only the run whose stamp changed the row notifies, so
 * concurrent runs warn once; the stamp is not a status change and leaves
 * version alone. Stamp and notice share a transaction, so a notice that fails
 * before commit leaves the stamp unset for the next run.
 */
class SendAutoReleaseWarnings implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $now = now();
        $until = $now->copy()->addHours((int) Settings::get('timers.auto_release_warning_hours'));

        Task::query()
            ->select(['id', 'ulid', 'poster_id', 'title', 'auto_release_at'])
            ->where('status', TaskStatus::ProofSubmitted)
            ->whereBetween('auto_release_at', [$now, $until])
            ->whereNull('auto_release_warned_at')
            ->lazyById(100)
            ->each(function (Task $task) use ($now): void {
                try {
                    $this->warn($task, $now);
                } catch (Throwable $e) {
                    report(new RuntimeException("The auto-release warning of task {$task->id} failed.", 0, $e));
                }
            });
    }

    private function warn(Task $task, Carbon $now): void
    {
        DB::transaction(function () use ($task, $now): void {
            $stamped = DB::table('tasks')
                ->where('id', $task->id)
                ->where('status', TaskStatus::ProofSubmitted->value)
                ->whereNull('auto_release_warned_at')
                ->update(['auto_release_warned_at' => $now]);

            if ($stamped !== 1) {
                return;
            }

            /** @var Carbon $releaseAt */
            $releaseAt = $task->auto_release_at;
            $when = $releaseAt->copy()->setTimezone(TaskService::LOCAL_TIMEZONE)->format('M j, g:i A');

            User::withTrashed()->findOrFail($task->poster_id)->notify(new TaskNotice(
                NotificationKind::AutoReleaseSoon,
                'Points release soon',
                "The points for \"{$task->title}\" go to your worker on {$when} unless you confirm sooner.",
                $task->ulid,
            ));
        });
    }
}

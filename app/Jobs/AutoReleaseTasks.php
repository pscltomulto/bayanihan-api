<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * Releases the points of every task whose proof waited timers.auto_release_hours
 * without a confirm. The select is a plain indexed read; TaskService::autoRelease
 * re-checks each task under its lock, so a task confirmed or disputed meanwhile
 * is skipped and a second run, even a concurrent one, pays nothing twice.
 */
class AutoReleaseTasks implements ShouldQueue
{
    use Queueable;

    public const BATCH = 100;

    public const MAX_BATCHES = 10;

    public function handle(TaskService $tasks): void
    {
        $now = now();
        $after = null;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $due = Task::query()
                ->select(['id', 'auto_release_at'])
                ->where('status', TaskStatus::ProofSubmitted)
                ->where('auto_release_at', '<=', $now)
                ->when($after, fn (Builder $query, array $after) => $query->where(fn (Builder $query) => $query
                    ->where('auto_release_at', '>', $after[0])
                    ->orWhere(fn (Builder $query) => $query->where('auto_release_at', $after[0])->where('id', '>', $after[1]))))
                ->orderBy('auto_release_at')
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();

            foreach ($due as $task) {
                try {
                    $tasks->autoRelease($task);
                } catch (Throwable $e) {
                    // Wrapped so a domain exception, never reported from a request, is reported here.
                    report(new RuntimeException("The auto-release of task {$task->id} failed.", 0, $e));
                }
            }

            if ($due->count() < self::BATCH) {
                return;
            }

            /** @var Task $last */
            $last = $due->last();
            /** @var Carbon $lastAt */
            $lastAt = $last->auto_release_at;
            $after = [$lastAt, $last->id];
        }
    }
}

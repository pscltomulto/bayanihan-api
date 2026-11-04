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
 * Cancels and refunds every open task past its deadline. The select is a plain
 * indexed read; TaskService::expire re-checks each task under its lock, so a
 * task picked or cancelled meanwhile is skipped and a second run, even a
 * concurrent one, refunds nothing twice.
 */
class ExpireTasks implements ShouldQueue
{
    use Queueable;

    public const BATCH = 100;

    public const MAX_BATCHES = 10;

    public function handle(TaskService $tasks): void
    {
        $now = now();
        $after = null;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $expired = Task::query()
                ->select(['id', 'poster_id', 'deadline_at'])
                ->where('status', TaskStatus::Open)
                ->where('deadline_at', '<=', $now)
                ->when($after, fn (Builder $query, array $after) => $query->where(fn (Builder $query) => $query
                    ->where('deadline_at', '>', $after[0])
                    ->orWhere(fn (Builder $query) => $query->where('deadline_at', $after[0])->where('id', '>', $after[1]))))
                ->orderBy('deadline_at')
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();

            foreach ($expired as $task) {
                try {
                    $tasks->expire($task);
                } catch (Throwable $e) {
                    // Wrapped so a domain exception, never reported from a request, is reported here.
                    report(new RuntimeException("The expiry of task {$task->id} failed.", 0, $e));
                }
            }

            if ($expired->count() < self::BATCH) {
                return;
            }

            /** @var Task $last */
            $last = $expired->last();
            /** @var Carbon $lastAt */
            $lastAt = $last->deadline_at;
            $after = [$lastAt, $last->id];
        }
    }
}

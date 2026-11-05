<?php

namespace App\Jobs;

use App\Models\Task;
use App\Services\RatingService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reveals the hidden ratings of tasks completed timers.rating_reveal_days ago
 * (decision 0007 Q11). The select is a plain indexed read; RatingService::revealDue
 * re-checks each task under its task and ratings locks, so a rating revealed
 * meanwhile, or by a concurrent run, is counted once.
 */
class RevealRatings implements ShouldQueue
{
    use Queueable;

    public const BATCH = 100;

    public const MAX_BATCHES = 10;

    public function handle(RatingService $ratings): void
    {
        $cutoff = now()->subDays((int) Settings::get('timers.rating_reveal_days'));
        $after = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            /** @var list<int> $due */
            $due = DB::table('ratings')
                ->join('tasks', 'tasks.id', '=', 'ratings.task_id')
                ->where('ratings.visible', false)
                ->where('ratings.task_id', '>', $after)
                ->where('tasks.completed_at', '<=', $cutoff)
                ->distinct()
                ->orderBy('ratings.task_id')
                ->limit(self::BATCH)
                ->pluck('ratings.task_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            foreach (Task::query()->whereKey($due)->orderBy('id')->get() as $task) {
                try {
                    $ratings->revealDue($task);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            if (count($due) < self::BATCH) {
                return;
            }

            $after = $due[count($due) - 1];
        }
    }
}

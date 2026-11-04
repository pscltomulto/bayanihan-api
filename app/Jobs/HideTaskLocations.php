<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Backstop for the completion transaction, which already sets hidden_at: every
 * ended task without one hides its exact pin from the worker
 * timers.pin_hide_days after it ended.
 *
 * The candidates are a plain read and the update touches task_locations only:
 * a JOIN UPDATE locks rows of both tables in whatever order the optimizer
 * picks, which can be the reverse of the task -> task_locations lock order.
 */
class HideTaskLocations implements ShouldQueue
{
    use Queueable;

    public const BATCH = 500;

    public function handle(): void
    {
        $days = (int) Settings::get('timers.pin_hide_days');

        DB::table('tasks')
            ->join('task_locations', 'task_locations.task_id', '=', 'tasks.id')
            ->whereNull('task_locations.hidden_at')
            ->whereIn('tasks.status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
            ->whereRaw('COALESCE(tasks.completed_at, tasks.cancelled_at) IS NOT NULL')
            ->select('tasks.id', DB::raw('COALESCE(tasks.completed_at, tasks.cancelled_at) AS ended_at'))
            ->chunkById(self::BATCH, fn (Collection $rows) => $this->hide($rows, $days), 'tasks.id', 'id');
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     */
    private function hide(Collection $rows, int $days): void
    {
        $cases = [];
        $bindings = [];

        foreach ($rows as $row) {
            $cases[] = "WHEN ? THEN DATE_ADD(?, INTERVAL {$days} DAY)";
            $bindings[] = $row->id;
            $bindings[] = $row->ended_at;
        }

        $ids = $rows->pluck('id')->all();
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        DB::update(
            'UPDATE `task_locations` SET `hidden_at` = CASE `task_id` '.implode(' ', $cases)." END WHERE `task_id` IN ({$placeholders}) AND `hidden_at` IS NULL",
            [...$bindings, ...$ids],
        );
    }
}

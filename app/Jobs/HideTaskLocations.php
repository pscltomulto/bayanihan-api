<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Backstop for the completion transaction, which already sets hidden_at: every
 * ended task without one hides its exact pin from the worker
 * timers.pin_hide_days after it ended.
 */
class HideTaskLocations implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $days = (int) Settings::get('timers.pin_hide_days');

        DB::table('task_locations')
            ->join('tasks', 'tasks.id', '=', 'task_locations.task_id')
            ->whereNull('task_locations.hidden_at')
            ->whereIn('tasks.status', [TaskStatus::Completed->value, TaskStatus::Cancelled->value])
            ->whereRaw('COALESCE(tasks.completed_at, tasks.cancelled_at) IS NOT NULL')
            ->update(['task_locations.hidden_at' => DB::raw("DATE_ADD(COALESCE(tasks.completed_at, tasks.cancelled_at), INTERVAL {$days} DAY)")]);
    }
}

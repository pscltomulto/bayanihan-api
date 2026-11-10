<?php

use App\Models\Task;
use App\Queries\Admin\DashboardStats;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plans of the dashboard's "today" task counts (fix round 2, C7): posted
| today ranges over tasks.created_at and completed today over
| tasks.completed_at, each through its own index rather than a table scan.
| SQL is captured from DashboardStats, then EXPLAINed with its bindings.
*/

beforeEach(fn () => W::boot());

/**
 * @return array<string, array{sql: string, bindings: array<int, mixed>}>
 */
function dashboardTaskQueries(): array
{
    $captured = [];
    DB::listen(function (QueryExecuted $executed) use (&$captured) {
        $sql = strtolower($executed->sql);

        if (! str_contains($sql, 'from `tasks`')) {
            return;
        }

        foreach (['created_at', 'completed_at'] as $column) {
            if (str_contains($sql, "`{$column}` >= ?")) {
                $captured[$column] ??= ['sql' => $executed->sql, 'bindings' => $executed->bindings];
            }
        }
    });

    Cache::forget(DashboardStats::CACHE_KEY);
    app(DashboardStats::class)->get();

    return $captured;
}

it('counts the tasks posted and completed today through tasks(created_at) and tasks(completed_at) (:dataset)', function (string $column, string $index) {
    $poster = T::viewer();
    $worker = T::viewer();

    foreach (range(1, 300) as $i) {
        $at = now()->subDays($i % 30)->subMinutes($i);
        Task::factory()->create([
            'poster_id' => $poster->id, 'worker_id' => $i % 2 === 0 ? $worker->id : null, 'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id,
            'status' => $i % 2 === 0 ? 'completed' : 'open', 'completed_at' => $i % 2 === 0 ? $at : null, 'completed_by' => $i % 2 === 0 ? 'poster' : null,
            'created_at' => $at,
        ]);
    }
    DB::statement('ANALYZE TABLE tasks');

    $query = dashboardTaskQueries()[$column] ?? null;

    expect($query)->not->toBeNull("The dashboard ran no ranged count on tasks.{$column}");
    $plan = array_values(array_filter(DB::select('EXPLAIN '.$query['sql'], $query['bindings']), fn (object $row) => $row->table === 'tasks'));
    expect($plan)->toHaveCount(1)
        ->and($plan[0]->key)->toBe($index)
        ->and($plan[0]->type)->toBe('range');
})->with([
    'posted today' => ['created_at', 'tasks_created_at_index'],
    'completed today' => ['completed_at', 'tasks_completed_at_index'],
]);

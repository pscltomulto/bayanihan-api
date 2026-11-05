<?php

use App\Jobs\RevealRatings;
use App\Models\Task;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plans of the Phase 7 job queries: the reveal job's candidate select and the
| purges' open-report probes. SQL is captured from the real job, then
| EXPLAINed with its bindings over a few hundred rows.
*/

beforeEach(fn () => W::boot());

/**
 * @return array{sql: string, bindings: array<int, mixed>}|null
 */
function trustCapture(Closure $match, Closure $run): ?array
{
    $captured = null;
    DB::listen(function (QueryExecuted $executed) use (&$captured, $match) {
        if ($captured === null && $match(strtolower($executed->sql))) {
            $captured = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    $run();

    return $captured;
}

/**
 * @return list<object>
 */
function trustExplain(array $query, string $table): array
{
    return array_values(array_filter(DB::select('EXPLAIN '.$query['sql'], $query['bindings']), fn (object $row) => $row->table === $table || str_starts_with((string) $row->table, $table)));
}

it('selects the reveal candidates through ratings_visible_task_index', function () {
    $poster = T::viewer();
    $worker = T::viewer();

    foreach (range(1, 300) as $i) {
        $task = Task::factory()->create([
            'poster_id' => $poster->id, 'worker_id' => $worker->id, 'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id,
            'status' => 'completed', 'completed_at' => now()->subDays($i % 12), 'completed_by' => 'poster',
        ]);
        R::rating($task, $poster, 4, visible: $i % 10 !== 0);

        if ($i % 3 === 0) {
            R::rating($task, $worker, 5, visible: $i % 10 !== 0);
        }
    }
    DB::statement('ANALYZE TABLE ratings');
    DB::statement('ANALYZE TABLE tasks');

    $query = trustCapture(
        fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, '`ratings`') && str_contains($sql, 'visible') && ! str_contains($sql, 'for update'),
        fn () => app()->call([new RevealRatings, 'handle']),
    );

    expect($query)->not->toBeNull('RevealRatings ran no select on ratings.visible');
    expect(trustExplain($query, 'ratings')[0]->key ?? null)->toBe('ratings_visible_task_index');
});

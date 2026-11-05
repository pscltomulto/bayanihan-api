<?php

use App\Jobs\PurgeApplicationPhotos;
use App\Jobs\PurgeChatImages;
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

/**
 * Ended tasks with chat images and application photos, and reports on a third of the tasks
 * and on chat messages of another third.
 */
function purgeCandidates(): void
{
    [$poster, $worker] = W::pair();

    foreach (range(1, 120) as $i) {
        $task = Task::factory()->create([
            'poster_id' => $poster->id, 'worker_id' => $worker->id, 'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id,
            'status' => $i % 2 ? 'completed' : 'cancelled', 'completed_at' => $i % 2 ? now()->subDays(40) : null,
            'cancelled_at' => $i % 2 ? null : now()->subDays(40), 'completed_by' => $i % 2 ? 'poster' : null,
        ]);
        $message = W::chat($task, $worker, 'Litrato', ['type' => 'image', 'image_path' => "chat/{$task->ulid}/x{$i}.jpg"]);

        if ($i % 3 === 0) {
            R::reportRow($poster, 'task', $task->id, $poster->id, $i % 2 ? 'open' : 'dismissed');
        } elseif ($i % 3 === 1) {
            R::reportRow($poster, 'chat_message', $message->id, $worker->id);
        }

        R::reportRow($worker, 'user', $poster->id + $i * 1000, $poster->id);
    }

    DB::statement('ANALYZE TABLE reports');
    DB::statement('ANALYZE TABLE tasks');
    DB::statement('ANALYZE TABLE chat_messages');
}

it('probes open reports for :dataset through reports_target_index', function (string $job) {
    purgeCandidates();

    $query = trustCapture(
        fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, '`reports`') && ! str_contains($sql, 'for update'),
        fn () => app()->call([new $job, 'handle']),
    );

    expect($query)->not->toBeNull("{$job} never looked at reports");
    $rows = trustExplain($query, 'reports');
    expect($rows)->not->toBeEmpty();

    foreach ($rows as $row) {
        expect($row->key)->toBe('reports_target_index');
    }
})->with([PurgeChatImages::class, PurgeApplicationPhotos::class]);

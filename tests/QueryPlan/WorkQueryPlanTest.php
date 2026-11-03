<?php

use App\Enums\TaskStatus;
use App\Jobs\AutoReleaseTasks;
use App\Jobs\ExpireTasks;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plans of the Phase 6 hot queries: the notification list per user and the
| two job selects. SQL is captured from the real endpoint or job, then
| EXPLAINed with its bindings over a few hundred rows (ANALYZE commits, hence
| DatabaseTruncation in tests/Pest.php).
*/

beforeEach(fn () => W::boot('me.notifications.index'));

/**
 * @return array{sql: string, bindings: array<int, mixed>}|null
 */
function captureFirst(Closure $match, Closure $run): ?array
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
function explainRows(array $query, string $table): array
{
    return array_values(array_filter(DB::select('EXPLAIN '.$query['sql'], $query['bindings']), fn (object $row) => $row->table === $table));
}

it('lists notifications through notifications_notifiable_created_index without a filesort', function () {
    $users = User::factory()->count(30)->create();
    $rows = [];
    foreach ($users as $user) {
        foreach (range(1, 20) as $i) {
            $rows[] = [
                'id' => (string) Str::uuid(), 'type' => 'accepted', 'notifiable_type' => 'user', 'notifiable_id' => $user->id,
                'data' => '{"kind":"accepted","title":"t","body":"b","task_ulid":null}', 'read_at' => $i % 3 ? now() : null,
                'created_at' => now()->subMinutes($i), 'updated_at' => now(),
            ];
        }
    }
    DB::table('notifications')->insert($rows);
    DB::statement('ANALYZE TABLE notifications');
    $viewer = $users->first();

    $query = captureFirst(
        fn (string $sql) => str_contains($sql, 'from `notifications`') && str_contains($sql, 'order by'),
        fn () => W::notifications($viewer, ['per_page' => 5])->assertOk(),
    );

    expect($query)->not->toBeNull('GET /me/notifications ran no ordered notifications query');
    $plan = explainRows($query, 'notifications');
    expect($plan)->toHaveCount(1)
        ->and($plan[0]->key)->toBe('notifications_notifiable_created_index')
        ->and((string) $plan[0]->Extra)->not->toContain('filesort');
});

it('selects due tasks for auto-release through tasks_status_auto_release_at_index', function () {
    $poster = T::viewer();
    $worker = T::viewer();
    $statuses = [TaskStatus::Open, TaskStatus::Completed, TaskStatus::Cancelled, TaskStatus::ProofSubmitted, TaskStatus::Completed];
    foreach (range(1, 400) as $i) {
        $status = $statuses[$i % count($statuses)];
        Task::factory()->create([
            'poster_id' => $poster->id, 'worker_id' => $status === TaskStatus::Open ? null : $worker->id,
            'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id, 'status' => $status,
            'auto_release_at' => $status === TaskStatus::Open ? null : now()->addHours(($i % 48) - 24),
        ]);
    }
    DB::statement('ANALYZE TABLE tasks');

    $query = captureFirst(
        fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'auto_release_at') && str_contains($sql, '`tasks`') && ! str_contains($sql, 'for update'),
        fn () => app()->call([new AutoReleaseTasks, 'handle']),
    );

    expect($query)->not->toBeNull('AutoReleaseTasks ran no select on auto_release_at');
    expect(explainRows($query, 'tasks')[0]->key ?? null)->toBe('tasks_status_auto_release_at_index');
});

it('selects open tasks past the deadline for expiry through tasks_status_deadline_at_index', function () {
    $poster = T::viewer();
    $worker = T::viewer();
    $statuses = [TaskStatus::Completed, TaskStatus::Cancelled, TaskStatus::Open, TaskStatus::Completed, TaskStatus::Assigned];
    foreach (range(1, 400) as $i) {
        $status = $statuses[$i % count($statuses)];
        Task::factory()->create([
            'poster_id' => $poster->id, 'worker_id' => $status === TaskStatus::Open ? null : $worker->id,
            'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id, 'status' => $status,
            'deadline_at' => now()->addHours(($i % 96) + 1),
        ]);
    }
    DB::statement('ANALYZE TABLE tasks');

    $query = captureFirst(
        fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'deadline_at') && str_contains($sql, '`tasks`') && ! str_contains($sql, 'for update'),
        fn () => app()->call([new ExpireTasks, 'handle']),
    );

    expect($query)->not->toBeNull('ExpireTasks ran no select on deadline_at');
    expect(explainRows($query, 'tasks')[0]->key ?? null)->toBe('tasks_status_deadline_at_index');
});

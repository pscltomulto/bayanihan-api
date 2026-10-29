<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\TaskFixtures as T;

/*
| The feed's bounding-box query must use the SPATIAL index on
| tasks.approx_location. ANALYZE TABLE commits the open transaction, so this
| suite uses DatabaseTruncation (tests/Pest.php) instead of RefreshDatabase.
| The SQL is captured from a real GET /tasks, then EXPLAINed with its own bindings.
*/

beforeEach(fn () => T::bootApi('tasks.index'));

/**
 * About 600 tasks spread over roughly 40 km around the city, most of them not open.
 */
function seedSpreadTasks(int $count = 600): void
{
    mt_srand(4326);
    $poster = T::viewer();
    $worker = T::viewer();
    $statuses = [TaskStatus::Open, TaskStatus::Assigned, TaskStatus::Completed, TaskStatus::Cancelled, TaskStatus::Completed, TaskStatus::Cancelled];

    foreach (range(1, $count) as $i) {
        $status = $statuses[$i % count($statuses)];
        Task::factory()->create([
            'poster_id' => $poster->id,
            'worker_id' => in_array($status, [TaskStatus::Assigned, TaskStatus::Completed], true) ? $worker->id : null,
            'barangay_id' => T::barangay()->id,
            'category_id' => T::category()->id,
            'status' => $status,
            'moderation' => $i % 17 === 0 ? TaskModeration::Held : TaskModeration::Clean,
            'approx_location' => new Point(
                T::SEARCH_LAT + mt_rand(-180, 180) / 1000,
                T::SEARCH_LNG + mt_rand(-190, 190) / 1000,
                4326,
            ),
        ]);
    }

    DB::statement('ANALYZE TABLE tasks');
}

/**
 * The first statement of a GET /tasks that holds the bounding-box test.
 *
 * @param  array<string, mixed>  $query
 * @return array{sql: string, bindings: array<int, mixed>}|null
 */
function captureFeedQuery(array $query): ?array
{
    $captured = null;
    DB::listen(function (QueryExecuted $executed) use (&$captured) {
        if ($captured === null && str_contains(strtolower($executed->sql), 'mbrcontains')) {
            $captured = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    T::get(T::viewer(), '/api/v1/tasks', $query)->assertOk();

    return $captured;
}

it('uses the spatial index on tasks.approx_location for a 3 km radius query', function () {
    seedSpreadTasks();

    $feed = captureFeedQuery(['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 3]);

    expect($feed)->not->toBeNull('The feed ran no MBRContains query');
    $plan = collect(DB::select('EXPLAIN '.$feed['sql'], $feed['bindings']));
    $tasks = $plan->first(fn (object $row) => $row->table === 'tasks');
    expect($tasks)->not->toBeNull()
        ->and($tasks->key)->toBe('tasks_approx_location_spatialindex');
});

it('uses the spatial index for a 1 km radius query with a category filter', function () {
    seedSpreadTasks();

    $feed = captureFeedQuery(['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 1, 'category' => 'car_wash']);

    expect($feed)->not->toBeNull('The feed ran no MBRContains query');
    $tasks = collect(DB::select('EXPLAIN '.$feed['sql'], $feed['bindings']))->first(fn (object $row) => $row->table === 'tasks');
    expect($tasks->key)->toBe('tasks_approx_location_spatialindex');
});

it('reads the newest-first feed in index order, without a filesort', function () {
    seedSpreadTasks();
    $captured = null;
    DB::listen(function (QueryExecuted $executed) use (&$captured) {
        $sql = strtolower($executed->sql);
        if ($captured === null && str_contains($sql, 'from `tasks`') && str_contains($sql, 'order by')) {
            $captured = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    T::get(T::viewer(), '/api/v1/tasks', ['sort' => 'newest'])->assertOk();

    expect($captured)->not->toBeNull('The feed ran no ordered tasks query');
    $tasks = collect(DB::select('EXPLAIN '.$captured['sql'], $captured['bindings']))->first(fn (object $row) => $row->table === 'tasks');
    expect($tasks->key)->toBe('tasks_feed_band_index')
        ->and((string) $tasks->Extra)->not->toContain('filesort');
});

it('reads the category-filtered newest feed in index order, without a filesort', function () {
    seedSpreadTasks();
    $other = Category::factory()->create(['key' => 'moving_help']);
    DB::statement('UPDATE tasks SET category_id = ? WHERE id % 4 <> 0', [$other->id]);
    DB::statement('ANALYZE TABLE tasks');
    $captured = null;
    DB::listen(function (QueryExecuted $executed) use (&$captured) {
        $sql = strtolower($executed->sql);
        if ($captured === null && str_contains($sql, 'from `tasks`') && str_contains($sql, 'order by')) {
            $captured = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    T::get(T::viewer(), '/api/v1/tasks', ['sort' => 'newest', 'category' => 'car_wash'])->assertOk();

    expect($captured)->not->toBeNull('The feed ran no ordered tasks query');
    $tasks = collect(DB::select('EXPLAIN '.$captured['sql'], $captured['bindings']))->first(fn (object $row) => $row->table === 'tasks');
    expect($tasks->key)->toBe('tasks_feed_category_band_index')
        ->and((string) $tasks->Extra)->not->toContain('filesort');
});

it('reads a worker\'s jobs list in index order, without a filesort', function () {
    expect(Route::has('api.v1.me.jobs.index'))->toBeTrue();
    seedSpreadTasks();
    $worker = User::query()->findOrFail(Task::query()->whereNotNull('worker_id')->value('worker_id'));
    $captured = null;
    DB::listen(function (QueryExecuted $executed) use (&$captured) {
        $sql = strtolower($executed->sql);
        if ($captured === null && str_contains($sql, 'from `tasks`') && str_contains($sql, 'worker_id') && str_contains($sql, 'order by')) {
            $captured = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    T::get($worker, '/api/v1/me/jobs')->assertOk();

    expect($captured)->not->toBeNull('The jobs list ran no ordered tasks query');
    $tasks = collect(DB::select('EXPLAIN '.$captured['sql'], $captured['bindings']))->first(fn (object $row) => $row->table === 'tasks');
    expect($tasks->key)->toBe('tasks_worker_id_created_at_ulid_index')
        ->and((string) $tasks->Extra)->not->toContain('filesort');
});

/**
 * The SQL and bindings of the last ordered tasks query a GET /tasks ran.
 *
 * @param  array<string, mixed>  $query
 * @return array{sql: string, bindings: array<int, mixed>}|null
 */
function captureLastOrderedFeedQuery(array $query): ?array
{
    $captured = null;
    DB::listen(function (QueryExecuted $executed) use (&$captured) {
        $sql = strtolower($executed->sql);
        if (str_contains($sql, 'from `tasks`') && str_contains($sql, 'order by')) {
            $captured = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    T::get(T::viewer(), '/api/v1/tasks', $query)->assertOk();

    return $captured;
}

it('reads a later newest-first page from its cursor on the band index, backwards and without a filesort', function () {
    seedSpreadTasks();
    $cursor = T::get(T::viewer(), '/api/v1/tasks', ['sort' => 'newest', 'per_page' => 20])->assertOk()->json('meta.next_cursor');
    expect($cursor)->toBeString();

    $captured = captureLastOrderedFeedQuery(['sort' => 'newest', 'per_page' => 20, 'cursor' => $cursor]);

    expect($captured)->not->toBeNull('The feed ran no ordered tasks query');
    $tasks = collect(DB::select('EXPLAIN '.$captured['sql'], $captured['bindings']))->first(fn (object $row) => $row->table === 'tasks');
    // MySQL 8.4 reads the (band, created_at, ulid) row comparison as a ref on (status, moderation) scanned backwards from the end.
    expect($tasks->key)->toBe('tasks_feed_band_index')
        ->and($tasks->type)->toBeIn(['ref', 'range'])
        ->and((string) $tasks->Extra)->toContain('Backward index scan')
        ->and((string) $tasks->Extra)->not->toContain('filesort');
});

it('reads the barangay-filtered newest feed in index order, without a filesort', function () {
    seedSpreadTasks();
    $other = Barangay::factory()->create();
    DB::statement('UPDATE tasks SET barangay_id = ? WHERE id % 4 <> 0', [$other->id]);
    DB::statement('ANALYZE TABLE tasks');

    $captured = captureLastOrderedFeedQuery(['sort' => 'newest', 'barangay' => T::barangay()->key]);

    expect($captured)->not->toBeNull('The feed ran no ordered tasks query');
    $tasks = collect(DB::select('EXPLAIN '.$captured['sql'], $captured['bindings']))->first(fn (object $row) => $row->table === 'tasks');
    expect($tasks->key)->toBe('tasks_feed_barangay_band_index')
        ->and((string) $tasks->Extra)->not->toContain('filesort');
});

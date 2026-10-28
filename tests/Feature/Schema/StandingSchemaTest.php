<?php

use App\Models\Task;
use App\Models\User;
use App\Models\UserStats;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.store', 'tasks.index', 'tasks.show'));

/**
 * @return object{type: string, nullable: string, default: string|null}
 */
function standingColumn(string $table, string $column): object
{
    return DB::selectOne(
        'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS `default` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column],
    );
}

/**
 * @return array<string, list<string>> index name => ordered columns
 */
function standingIndexes(string $table): array
{
    $rows = DB::select('SELECT INDEX_NAME AS name, COLUMN_NAME AS col FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]);
    $indexes = [];

    foreach ($rows as $row) {
        $indexes[$row->name][] = $row->col;
    }

    return $indexes;
}

it('adds user_stats.standing as TINYINT UNSIGNED NOT NULL DEFAULT 100', function () {
    $column = standingColumn('user_stats', 'standing');

    expect($column)->not->toBeNull('user_stats.standing is missing')
        ->and($column->type)->toBe('tinyint unsigned')
        ->and($column->nullable)->toBe('NO')
        ->and((string) $column->default)->toBe('100');
});

it('indexes user_stats.standing as user_stats_standing_index', function () {
    expect(standingIndexes('user_stats')['user_stats_standing_index'] ?? null)->toBe(['standing']);
});

it('adds tasks.standing_band as TINYINT UNSIGNED NOT NULL with no default', function () {
    $column = standingColumn('tasks', 'standing_band');

    expect($column)->not->toBeNull('tasks.standing_band is missing')
        ->and($column->type)->toBe('tinyint unsigned')
        ->and($column->nullable)->toBe('NO')
        ->and($column->default)->toBeNull();
});

it('refuses a task insert that does not name standing_band', function () {
    $task = T::task(T::poster(0));
    $required = collect(DB::select(
        "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%' AND EXTRA NOT LIKE '%GENERATED%'",
    ))->pluck('name')->reject(fn (string $name) => $name === 'standing_band')->values();
    $columns = $required->map(fn (string $name) => "`{$name}`")->implode(', ');
    $select = $required->map(fn (string $name) => $name === 'ulid' ? "'01JBF6Q2M8R4T6V8X0Z2B4D6F8'" : "`{$name}`")->implode(', ');

    expect(fn () => DB::statement("INSERT INTO tasks ({$columns}) SELECT {$select} FROM tasks WHERE id = ?", [$task->id]))
        ->toThrow(QueryException::class, 'standing_band');
});

it('creates the three band feed indexes with the documented column order', function () {
    $indexes = standingIndexes('tasks');

    expect($indexes['tasks_feed_band_index'] ?? null)->toBe(['status', 'moderation', 'standing_band', 'created_at', 'ulid'])
        ->and($indexes['tasks_feed_category_band_index'] ?? null)->toBe(['status', 'moderation', 'category_id', 'standing_band', 'created_at', 'ulid'])
        ->and($indexes['tasks_feed_barangay_band_index'] ?? null)->toBe(['status', 'moderation', 'barangay_id', 'standing_band', 'created_at', 'ulid']);
});

it('drops the three Phase 4 feed indexes', function () {
    $columns = array_values(standingIndexes('tasks'));

    expect($columns)->not->toContain(['status', 'moderation', 'created_at', 'ulid'])
        ->not->toContain(['status', 'moderation', 'category_id', 'created_at', 'ulid'])
        ->not->toContain(['status', 'moderation', 'barangay_id', 'created_at', 'ulid']);
});

it('keeps the poster and worker list indexes and the spatial index', function () {
    $indexes = standingIndexes('tasks');

    expect(array_values($indexes))->toContain(['poster_id', 'created_at', 'ulid'])
        ->toContain(['worker_id', 'created_at', 'ulid'])
        ->and($indexes['tasks_approx_location_spatialindex'] ?? null)->toBe(['approx_location']);
});

it('gives every new user a standing of 100', function () {
    $user = User::factory()->create();

    expect($user->stats->fresh()->standing)->toBe(100)
        ->and(A::standing($user))->toBe(100)
        ->and(A::band(100))->toBe(2);
});

it('stores the band of the poster standing when a task is posted (:dataset)', function (int $standing, int $band) {
    $poster = T::poster(1000);
    A::setStanding($poster, $standing);

    $ulid = T::post($poster, T::payload())->assertCreated()->json('data.ulid');

    expect((int) DB::table('tasks')->where('ulid', $ulid)->value('standing_band'))->toBe($band);
})->with([
    '100' => [100, 2],
    '85' => [85, 2],
    '80' => [80, 2],
    '79' => [79, 1],
    '70' => [70, 1],
    '50' => [50, 1],
    '49' => [49, 0],
    '30' => [30, 0],
    '0' => [0, 0],
]);

it('shows standing and standing_band in no task, card or posting response', function () {
    $poster = T::poster(1000);
    A::setStanding($poster, 70);
    $created = T::post($poster, T::payload())->assertCreated();
    $task = Task::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();
    $viewer = T::viewer();

    $responses = [
        'create' => $created,
        'show as poster' => T::get($poster, "/api/v1/tasks/{$task->ulid}"),
        'show as stranger' => T::get($viewer, "/api/v1/tasks/{$task->ulid}"),
        'feed' => T::get($viewer, '/api/v1/tasks'),
        'feed as poster' => T::get($poster, '/api/v1/tasks'),
    ];

    foreach ($responses as $response) {
        $response->assertSuccessful();
        A::assertNoKeys($response->json(), ['standing', 'standing_band']);
    }
});

it('hides standing_band from a serialized task', function () {
    $task = T::task(T::poster(0), ['standing_band' => 1]);

    expect($task->toArray())->not->toHaveKey('standing_band')
        ->and((new Task)->getHidden())->toContain('standing_band');
});

it('casts standing and standing_band to integers', function () {
    $user = User::factory()->create();
    A::setStanding($user, 64);
    $task = T::task(T::poster(0), ['standing_band' => 1]);

    expect($user->stats->fresh()->standing)->toBe(64)
        ->and($task->fresh()->standing_band)->toBe(1);
});

it('returns the users below 50 from the flaggedForReview scope, and not 50 or 100', function () {
    $at49 = User::factory()->create();
    $at0 = User::factory()->create();
    $at50 = User::factory()->create();
    $at100 = User::factory()->create();
    A::setStanding($at49, 49);
    A::setStanding($at0, 0);
    A::setStanding($at50, 50);

    $flagged = UserStats::query()->flaggedForReview()->pluck('user_id')->all();

    expect($flagged)->toEqualCanonicalizing([$at49->id, $at0->id])
        ->not->toContain($at50->id, $at100->id);
});

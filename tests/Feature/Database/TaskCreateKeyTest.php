<?php

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function createKeyColumn(): ?object
{
    return DB::selectOne(
        "SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'create_key'",
    );
}

it('adds a nullable VARCHAR(64) create_key column to tasks', function () {
    $column = createKeyColumn();

    expect($column)->not->toBeNull()
        ->and($column->type)->toBe('varchar(64)')
        ->and($column->nullable)->toBe('YES');
});

it('has a unique index on (poster_id, create_key) in that order', function () {
    $columns = DB::select(
        "SELECT COLUMN_NAME AS name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND NON_UNIQUE = 0 AND INDEX_NAME IN (SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'create_key') ORDER BY INDEX_NAME, SEQ_IN_INDEX",
    );

    expect(array_column($columns, 'name'))->toBe(['poster_id', 'create_key']);
});

it('rejects two tasks of one poster with the same create_key', function () {
    $poster = User::factory()->tier1()->create();
    Task::factory()->create(['poster_id' => $poster->id, 'create_key' => 'same-key-0001']);

    expect(fn () => Task::factory()->create(['poster_id' => $poster->id, 'create_key' => 'same-key-0001']))
        ->toThrow(QueryException::class);
});

it('allows the same create_key for two different posters', function () {
    Task::factory()->create(['create_key' => 'same-key-0001']);
    Task::factory()->create(['create_key' => 'same-key-0001']);

    expect(Task::query()->where('create_key', 'same-key-0001')->count())->toBe(2);
});

it('allows any number of tasks without a create_key for one poster', function () {
    $poster = User::factory()->tier1()->create();
    Task::factory()->count(3)->create(['poster_id' => $poster->id, 'create_key' => null]);

    expect(Task::query()->where('poster_id', $poster->id)->count())->toBe(3);
});

it('keeps create_key out of the model array and JSON', function () {
    $task = Task::factory()->create(['create_key' => 'secret-key-1']);

    expect($task->toArray())->not->toHaveKey('create_key')
        ->and($task->toJson())->not->toContain('secret-key-1');
});

it('is not mass assignable', function () {
    expect((new Task)->isFillable('create_key'))->toBeFalse();
});

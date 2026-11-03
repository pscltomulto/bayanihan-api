<?php

use App\Models\ChatMessage;
use App\Models\Task;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::boot());

/**
 * @return object{type: string, nullable: string, default: string|null}|null
 */
function workColumn(string $table, string $column): ?object
{
    return DB::selectOne(
        'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS `default` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column],
    );
}

/**
 * @return array<string, array{columns: list<string>, unique: bool}> index name => ordered columns
 */
function workIndexes(string $table): array
{
    $rows = DB::select('SELECT INDEX_NAME AS name, COLUMN_NAME AS col, NON_UNIQUE AS non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]);
    $indexes = [];

    foreach ($rows as $row) {
        $indexes[$row->name]['columns'][] = $row->col;
        $indexes[$row->name]['unique'] = (int) $row->non_unique === 0;
    }

    return $indexes;
}

it('adds tasks.proof_photos_required as BOOLEAN NOT NULL with no default', function () {
    $column = workColumn('tasks', 'proof_photos_required');

    expect($column)->not->toBeNull('tasks.proof_photos_required is missing')
        ->and($column->type)->toBe('tinyint(1)')
        ->and($column->nullable)->toBe('NO')
        ->and($column->default)->toBeNull();
});

it('refuses a task insert that does not name proof_photos_required', function () {
    $task = T::task(T::poster(0));
    $required = collect(DB::select(
        "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%' AND EXTRA NOT LIKE '%GENERATED%'",
    ))->pluck('name')->reject(fn (string $name) => $name === 'proof_photos_required')->values();
    $columns = $required->map(fn (string $name) => "`{$name}`")->implode(', ');
    $select = $required->map(fn (string $name) => $name === 'ulid' ? "'01JBF6Q2M8R4T6V8X0Z2B4D6F9'" : "`{$name}`")->implode(', ');

    expect(workColumn('tasks', 'proof_photos_required'))->not->toBeNull('tasks.proof_photos_required is missing')
        ->and(fn () => DB::statement("INSERT INTO tasks ({$columns}) SELECT {$select} FROM tasks WHERE id = ?", [$task->id]))
        ->toThrow(QueryException::class, 'proof_photos_required');
});

it('adds the three reminder stamps to tasks as nullable timestamps (:dataset)', function (string $name) {
    $column = workColumn('tasks', $name);

    expect($column)->not->toBeNull("tasks.{$name} is missing")
        ->and($column->type)->toBe('timestamp')
        ->and($column->nullable)->toBe('YES')
        ->and($column->default)->toBeNull();
})->with(['pick_reminded_at', 'deadline_reminded_at', 'auto_release_warned_at']);

it('keeps the reminder stamps out of the serialised task model', function () {
    $task = T::task(T::poster(0));
    DB::table('tasks')->where('id', $task->id)->update(['pick_reminded_at' => now(), 'deadline_reminded_at' => now(), 'auto_release_warned_at' => now()]);

    expect(array_keys($task->fresh()->toArray()))->not->toContain('pick_reminded_at')
        ->not->toContain('deadline_reminded_at')
        ->not->toContain('auto_release_warned_at');
});

it('adds chat_messages.ulid as CHAR(26) NOT NULL with a unique index', function () {
    $column = workColumn('chat_messages', 'ulid');
    $unique = collect(workIndexes('chat_messages'))->first(fn (array $index) => $index['columns'] === ['ulid']);

    expect($column)->not->toBeNull('chat_messages.ulid is missing')
        ->and($column->type)->toBe('char(26)')
        ->and($column->nullable)->toBe('NO')
        ->and($unique)->not->toBeNull()
        ->and($unique['unique'] ?? false)->toBeTrue();
});

it('adds chat_messages.worker_id as a NOT NULL foreign key to users', function () {
    $column = workColumn('chat_messages', 'worker_id');
    $fk = DB::selectOne(
        "SELECT REFERENCED_TABLE_NAME AS t, REFERENCED_COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_messages' AND COLUMN_NAME = 'worker_id' AND REFERENCED_TABLE_NAME IS NOT NULL",
    );

    expect($column)->not->toBeNull('chat_messages.worker_id is missing')
        ->and($column->type)->toBe('bigint unsigned')
        ->and($column->nullable)->toBe('NO')
        ->and($fk?->t)->toBe('users')
        ->and($fk?->c)->toBe('id');
});

it('indexes chat_messages by (task_id, worker_id, id) and drops chat_messages_task_id_id_index', function () {
    $indexes = workIndexes('chat_messages');

    expect(array_column($indexes, 'columns'))->toContain(['task_id', 'worker_id', 'id'])
        ->not->toContain(['task_id', 'id'])
        ->and(array_keys($indexes))->not->toContain('chat_messages_task_id_id_index');
});

it('creates the two notification indexes with the documented names and column order', function () {
    $indexes = workIndexes('notifications');

    expect($indexes['notifications_notifiable_created_index']['columns'] ?? null)->toBe(['notifiable_type', 'notifiable_id', 'created_at', 'id'])
        ->and($indexes['notifications_notifiable_read_index']['columns'] ?? null)->toBe(['notifiable_type', 'notifiable_id', 'read_at']);
});

it('gives a chat message a ulid route key and a worker relation', function () {
    $poster = T::poster(0);
    $worker = T::viewer();
    $task = T::assignedTask($poster, $worker);

    $message = ChatMessage::factory()->create(['task_id' => $task->id]);

    expect($message->ulid)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($message->getRouteKeyName())->toBe('ulid')
        ->and($message->worker_id)->toBe($worker->id)
        ->and($message->worker->is($worker))->toBeTrue();
});

it('refuses a chat message without a worker of the pairing', function () {
    $task = T::assignedTask(T::poster(0), T::viewer());

    expect(fn () => DB::table('chat_messages')->insert([
        'ulid' => (string) Str::ulid(), 'task_id' => $task->id, 'sender_id' => $task->poster_id,
        'type' => 'text', 'body' => 'Hello', 'flagged' => false, 'created_at' => now(),
    ]))->toThrow(QueryException::class, 'worker_id');
});

it('makes the task factory choose proof photos required and the cast a boolean', function () {
    $task = Task::factory()->create();

    expect($task->fresh()->proof_photos_required)->toBeTrue();
});

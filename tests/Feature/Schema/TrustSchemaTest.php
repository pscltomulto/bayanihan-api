<?php

use App\Enums\DisputeStatus;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\Rating;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 2: the add_phase_7_trust_columns migration. The down() step is
| DDL, which would commit the test transaction and drop columns the rest of
| the suite needs, so it is not exercised here.
*/

beforeEach(fn () => W::boot());

/**
 * @return object{type: string, nullable: string, default: string|null}|null
 */
function trustColumn(string $table, string $column): ?object
{
    return DB::selectOne(
        'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS `default` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column],
    );
}

/**
 * @return array<string, array{unique: bool, columns: list<string>}>
 */
function trustIndexes(string $table): array
{
    $indexes = [];

    foreach (DB::select('SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS col FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]) as $row) {
        $indexes[$row->name] ??= ['unique' => (int) $row->non_unique === 0, 'columns' => []];
        $indexes[$row->name]['columns'][] = $row->col;
    }

    return $indexes;
}

it('adds :dataset as CHAR(26) NOT NULL with a unique index on ulid alone', function (string $table) {
    $column = trustColumn($table, 'ulid');

    expect($column)->not->toBeNull("{$table}.ulid is missing")
        ->and($column->type)->toBe('char(26)')
        ->and($column->nullable)->toBe('NO');

    $unique = array_filter(trustIndexes($table), fn (array $index) => $index['unique'] && $index['columns'] === ['ulid']);
    expect($unique)->toHaveCount(1);
})->with(['ratings', 'dispute_evidence']);

it('indexes ratings as ratings_visible_task_index (visible, task_id) for the reveal job', function () {
    expect(trustIndexes('ratings')['ratings_visible_task_index'] ?? null)->toBe(['unique' => false, 'columns' => ['visible', 'task_id']]);
});

it('indexes dispute_evidence by (dispute_id, user_id) to count a side\'s photos', function () {
    $matching = array_filter(trustIndexes('dispute_evidence'), fn (array $index) => $index['columns'] === ['dispute_id', 'user_id']);

    expect($matching)->toHaveCount(1);
});

it('indexes reports as reports_target_index (reportable_type, reportable_id, status)', function () {
    expect(trustIndexes('reports')['reports_target_index'] ?? null)->toBe(['unique' => false, 'columns' => ['reportable_type', 'reportable_id', 'status']]);
});

it('keeps the reports unique key on (reporter_id, reportable_type, reportable_id)', function () {
    $unique = array_filter(trustIndexes('reports'), fn (array $index) => $index['unique'] && $index['columns'] === ['reporter_id', 'reportable_type', 'reportable_id']);

    expect($unique)->toHaveCount(1);
});

it('adds tasks.cancel_requested_by as a nullable BIGINT UNSIGNED and cancel_requested_at as a nullable TIMESTAMP', function () {
    $by = trustColumn('tasks', 'cancel_requested_by');
    $at = trustColumn('tasks', 'cancel_requested_at');

    expect($by)->not->toBeNull('tasks.cancel_requested_by is missing')
        ->and($by->type)->toBe('bigint unsigned')
        ->and($by->nullable)->toBe('YES')
        ->and($by->default)->toBeNull()
        ->and($at)->not->toBeNull('tasks.cancel_requested_at is missing')
        ->and($at->type)->toBe('timestamp')
        ->and($at->nullable)->toBe('YES')
        ->and($at->default)->toBeNull();
});

it('references users from tasks.cancel_requested_by with ON DELETE RESTRICT', function () {
    $fk = DB::selectOne(
        "SELECT k.REFERENCED_TABLE_NAME AS ref_table, k.REFERENCED_COLUMN_NAME AS ref_column, r.DELETE_RULE AS delete_rule
         FROM information_schema.KEY_COLUMN_USAGE k
         JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'tasks' AND k.COLUMN_NAME = 'cancel_requested_by'",
    );

    expect($fk)->not->toBeNull('tasks.cancel_requested_by has no foreign key')
        ->and($fk->ref_table)->toBe('users')
        ->and($fk->ref_column)->toBe('id')
        ->and($fk->delete_rule)->toBe('RESTRICT');
});

it('refuses a cancel_requested_by that is not a user', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    expect(trustColumn('tasks', 'cancel_requested_by'))->not->toBeNull('tasks.cancel_requested_by is missing');

    expect(fn () => DB::table('tasks')->where('id', $task->id)->update(['cancel_requested_by' => 999999999]))->toThrow(QueryException::class, 'foreign key');
});

it('refuses a second rating with the same ulid and a rating without a ulid', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $first = R::rating($task, $poster, 5);

    expect(fn () => DB::table('ratings')->insert([
        'ulid' => $first->ulid, 'task_id' => $task->id, 'from_user_id' => $worker->id, 'to_user_id' => $poster->id,
        'role_of_rated' => 'poster', 'stars' => 4, 'visible' => false, 'created_at' => now(),
    ]))->toThrow(QueryException::class);
    expect(fn () => DB::table('ratings')->insert([
        'task_id' => $task->id, 'from_user_id' => $worker->id, 'to_user_id' => $poster->id,
        'role_of_rated' => 'poster', 'stars' => 4, 'visible' => false, 'created_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('gives Rating a ulid route key generated on create', function () {
    $rating = Rating::factory()->create();

    expect((new Rating)->getRouteKeyName())->toBe('ulid')
        ->and((new Rating)->uniqueIds())->toBe(['ulid'])
        ->and($rating->ulid)->toBeString()
        ->and(strlen($rating->ulid))->toBe(26)
        ->and(DB::table('ratings')->where('id', $rating->id)->value('ulid'))->toBe($rating->ulid);
});

it('gives DisputeEvidence a ulid generated on create', function () {
    $evidence = DisputeEvidence::factory()->create();

    expect((new DisputeEvidence)->uniqueIds())->toBe(['ulid'])
        ->and(strlen((string) $evidence->ulid))->toBe(26)
        ->and(DB::table('dispute_evidence')->where('id', $evidence->id)->value('ulid'))->toBe($evidence->ulid);
});

it('makes a valid dispute for each factory state (:dataset)', function (string $state, DisputeStatus $status) {
    $dispute = Dispute::factory()->{$state}()->create();

    expect($dispute->fresh()->status)->toBe($status)
        ->and(strlen($dispute->ulid))->toBe(26);

    if ($status === DisputeStatus::Resolved) {
        expect($dispute->fresh()->resolved_at)->not->toBeNull()
            ->and($dispute->fresh()->outcome)->not->toBeNull();
    } else {
        expect($dispute->fresh()->resolved_at)->toBeNull();
    }
})->with([
    'awaitingResponse' => ['awaitingResponse', DisputeStatus::AwaitingResponse],
    'open' => ['open', DisputeStatus::Open],
    'resolved' => ['resolved', DisputeStatus::Resolved],
]);

it('casts cancel_requested_at to a date and relates cancelRequester to the user', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['cancel_requested_by' => $worker->id, 'cancel_requested_at' => now()]);

    $fresh = Task::query()->findOrFail($task->id);

    expect($fresh->cancel_requested_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($fresh->cancelRequester)->toBeInstanceOf(User::class)
        ->and($fresh->cancelRequester->id)->toBe($worker->id);
});

it('leaves a new task without a pending cancel request by default', function () {
    $task = T::task(T::poster(0));

    expect($task->fresh()->getAttributes())->toHaveKeys(['cancel_requested_by', 'cancel_requested_at'])
        ->and($task->fresh()->cancel_requested_by)->toBeNull()
        ->and($task->fresh()->cancel_requested_at)->toBeNull();
});

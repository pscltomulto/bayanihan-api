<?php

use Illuminate\Support\Facades\DB;

/*
| Run I1b task 2: the consents table (decision 0012, Q4). Insert-only, so it
| has accepted_at and no created_at/updated_at.
*/

/**
 * @return array<string, object{type: string, nullable: string}>
 */
function consentColumns(): array
{
    $columns = [];

    foreach (DB::select('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['consents']) as $row) {
        $columns[$row->name] = $row;
    }

    return $columns;
}

it('has exactly the planned columns, types and nullability', function () {
    $columns = consentColumns();

    expect(array_keys($columns))->toEqualCanonicalizing(['id', 'user_id', 'kind', 'version', 'verification_id', 'ip', 'user_agent', 'accepted_at']);

    $shape = array_map(fn (object $c) => [strtolower($c->type), $c->nullable], $columns);

    expect($shape)->toMatchArray([
        'id' => ['bigint unsigned', 'NO'],
        'user_id' => ['bigint unsigned', 'NO'],
        'kind' => ['varchar(32)', 'NO'],
        'version' => ['varchar(32)', 'NO'],
        'verification_id' => ['bigint unsigned', 'YES'],
        'ip' => ['varchar(45)', 'YES'],
        'user_agent' => ['varchar(255)', 'YES'],
        'accepted_at' => ['timestamp', 'NO'],
    ]);
});

it('references users and verifications', function () {
    $foreign = DB::select(
        'SELECT COLUMN_NAME AS col, REFERENCED_TABLE_NAME AS ref FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
        ['consents'],
    );

    expect(collect($foreign)->pluck('ref', 'col')->all())->toEqual(['user_id' => 'users', 'verification_id' => 'verifications']);
});

it('indexes user_id, kind, accepted_at', function () {
    $rows = DB::select('SELECT INDEX_NAME AS name, COLUMN_NAME AS col FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', ['consents']);
    $indexes = collect($rows)->groupBy('name')->map(fn ($cols) => $cols->pluck('col')->all())->values()->all();

    expect($indexes)->toContain(['user_id', 'kind', 'accepted_at']);
});

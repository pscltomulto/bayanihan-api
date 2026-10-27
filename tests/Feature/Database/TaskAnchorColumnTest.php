<?php

use App\Models\Task;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('declares tasks.approx_anchor NOT NULL with no default, so every insert must choose', function () {
    $column = DB::selectOne(
        "SELECT IS_NULLABLE AS nullable, COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'approx_anchor'",
    );

    expect($column->nullable)->toBe('NO')
        ->and($column->d)->toBeNull();
});

it('refuses a task row inserted without approx_anchor', function () {
    $row = Task::factory()->make()->getAttributes();
    unset($row['approx_anchor'], $row['ulid']);
    $row['ulid'] = strtolower((string) Str::ulid());
    $row['approx_location'] = DB::raw("ST_GeomFromText('POINT(123.3 9.3)', 4326, 'axis-order=long-lat')");
    $row['created_at'] = $row['updated_at'] = now();

    expect(fn () => DB::table('tasks')->insert($row))->toThrow(QueryException::class);
});

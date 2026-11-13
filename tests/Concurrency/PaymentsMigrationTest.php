<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\PaymentFixtures as PF;

/*
| Plan task 3: the Phase 9 schema migration is upgrade-safe. It runs down and
| up on tables that already hold rows: existing payout accounts get unique
| ulids, one live default per user is kept, and nothing is lost.
|
| MySQL commits on DDL, so this cannot run inside the RefreshDatabase
| transaction of tests/Feature; it lives in this DatabaseTruncation suite and
| always leaves the migration applied (afterEach re-runs up() if a failed
| assertion left it rolled back).
|
| The migration is found by content: the one migration file that adds
| payout_accounts.default_key.
*/

function phase9SchemaMigrationFile(): string
{
    $files = array_values(array_filter(glob(base_path('database/migrations/*.php')) ?: [], fn (string $file) => str_contains((string) file_get_contents($file), 'default_key')));
    expect($files)->toHaveCount(1, 'Expected one migration adding payout_accounts.default_key');

    return $files[0];
}

function phase9SchemaMigration(): Migration
{
    return require phase9SchemaMigrationFile();
}

beforeEach(fn () => PF::boot());

afterEach(function () {
    if (! Schema::hasColumn('payout_accounts', 'default_key')) {
        phase9SchemaMigration()->up();
    }
});

/**
 * Rows in the pre-Phase-9 shape: payout accounts without a ulid (one live
 * default, one other, one deleted default), a cash-in and a requested cash-out.
 *
 * @return array{user: int, accounts: list<int>}
 */
function phase9OldRows(): array
{
    $user = PF::tierTwo();
    $other = PF::tierTwo();
    $at = now()->subDays(3)->toDateTimeString();
    $row = fn (int $userId, string $number, bool $default, ?string $deleted = null) => DB::table('payout_accounts')->insertGetId([
        'user_id' => $userId, 'channel' => 'gcash', 'account_number' => $number, 'account_name' => 'Rosa Maria Dumaguete',
        'is_default' => $default, 'created_at' => $at, 'updated_at' => $at, 'deleted_at' => $deleted,
    ]);

    $accounts = [
        $row($user->id, '09171234567', true),
        $row($user->id, '09181234567', false),
        $row($user->id, '09191234567', true, $at),
        $row($other->id, '09201234567', true),
    ];

    DB::table('cash_ins')->insert([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'points' => 500, 'amount_charged_centavos' => 50000,
        'provider' => 'fake', 'channel' => 'gcash', 'status' => 'pending', 'created_at' => $at, 'updated_at' => $at,
    ]);
    DB::table('cash_outs')->insert([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'payout_account_id' => $accounts[0], 'channel' => 'gcash',
        'account_number' => '09171234567', 'account_name' => 'Rosa Maria Dumaguete', 'points' => 1000, 'fee' => 15, 'net_amount' => 985,
        'provider' => 'fake', 'status' => 'requested', 'retry_count' => 0, 'created_at' => $at, 'updated_at' => $at,
    ]);

    return ['user' => $user->id, 'accounts' => $accounts];
}

it('rolls back and re-applies on tables with rows, backfilling a unique ulid for every existing payout account', function () {
    $migration = phase9SchemaMigration();
    $migration->down();
    expect(Schema::hasColumn('payout_accounts', 'ulid'))->toBeFalse();

    $old = phase9OldRows();
    $migration->up();

    $ulids = DB::table('payout_accounts')->orderBy('id')->pluck('ulid')->all();
    expect($ulids)->toHaveCount(4)
        ->and(array_filter($ulids, fn ($u) => is_string($u) && strlen($u) === 26))->toHaveCount(4)
        ->and(array_unique($ulids))->toHaveCount(4)
        ->and(DB::table('payout_accounts')->whereNotNull('default_key')->orderBy('id')->pluck('id')->all())->toBe([$old['accounts'][0], $old['accounts'][3]])
        ->and(DB::table('cash_ins')->count())->toBe(1)
        ->and(DB::table('cash_outs')->count())->toBe(1)
        ->and(DB::table('cash_outs')->value('attempt'))->toBe(0)
        ->and((bool) DB::table('cash_outs')->value('outcome_unknown'))->toBeFalse();
});

it('rolls back with Phase 9 rows present and re-applies cleanly', function () {
    $migration = phase9SchemaMigration();
    $migration->down();
    phase9OldRows();
    $migration->up();
    DB::table('cash_ins')->update(['request_key' => 'upgrade-key-1', 'expires_at' => now()]);
    DB::table('cash_outs')->update(['request_key' => 'upgrade-key-2', 'attempt' => 1, 'held_reason' => 'frozen']);

    $migration->down();
    expect(Schema::hasColumns('cash_ins', ['request_key', 'expires_at']))->toBeFalse()
        ->and(DB::table('payout_accounts')->count())->toBe(4);

    $migration->up();
    expect(Schema::hasColumns('payout_accounts', ['ulid', 'default_key']))->toBeTrue()
        ->and(DB::table('payout_accounts')->whereNull('ulid')->count())->toBe(0);
});

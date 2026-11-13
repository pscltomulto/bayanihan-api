<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\PaymentFixtures as PF;

/*
| Fix round 1 (9a) E7: cash_outs.provider is added on a table that already
| holds cash-outs; every existing one was sent through the fake gateway, the
| only one built, so it is backfilled as fake. DDL commits, so this lives in
| the DatabaseTruncation suite and always leaves the migration applied.
*/

function cashOutProviderMigration(): Migration
{
    $files = glob(base_path('database/migrations/*_add_provider_to_cash_outs.php')) ?: [];
    expect($files)->toHaveCount(1);

    return require $files[0];
}

beforeEach(fn () => PF::boot());

afterEach(function () {
    if (! Schema::hasColumn('cash_outs', 'provider')) {
        cashOutProviderMigration()->up();
    }
});

it('backfills existing cash-outs with the fake provider and rolls back cleanly', function () {
    $migration = cashOutProviderMigration();
    $migration->down();
    [$user, $account] = PF::tierTwoWithAccount();
    DB::table('cash_outs')->insert([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'payout_account_id' => $account->id, 'channel' => 'gcash',
        'account_number' => PF::NUMBER, 'account_name' => (string) $user->legal_name, 'points' => 1000, 'fee' => 15, 'net_amount' => 985,
        'status' => 'requested', 'retry_count' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $migration->up();

    expect(DB::table('cash_outs')->pluck('provider')->all())->toBe(['fake']);

    $migration->down();
    expect(Schema::hasColumn('cash_outs', 'provider'))->toBeFalse()
        ->and(DB::table('cash_outs')->count())->toBe(1);
});

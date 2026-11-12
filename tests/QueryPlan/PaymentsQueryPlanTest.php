<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\WalletFixtures as WF;

/*
| Plans of the Phase 9 reads (plan tasks 4 and 11). SQL is captured from the
| real endpoint or job, then EXPLAINed with its bindings. Indexes are matched
| by their columns (information_schema), not by name.
*/

beforeEach(fn () => PF::boot());

/**
 * @return list<string> columns of the named index, in order
 */
function paymentsPlanIndexColumns(string $table, ?string $index): array
{
    if ($index === null) {
        return [];
    }

    return array_column(DB::select(
        'SELECT COLUMN_NAME AS col FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
        [$table, $index],
    ), 'col');
}

/**
 * Run $act and capture every statement on $table that contains all of $needles.
 *
 * @param  list<string>  $needles
 * @return list<array{sql: string, bindings: array<int, mixed>}>
 */
function paymentsPlanCapture(string $table, Closure $act, array $needles = []): array
{
    $captured = [];
    DB::listen(function (QueryExecuted $executed) use (&$captured, $table, $needles) {
        $sql = strtolower($executed->sql);

        if (! str_contains($sql, "`{$table}`")) {
            return;
        }

        foreach ($needles as $needle) {
            if (! str_contains($sql, strtolower($needle))) {
                return;
            }
        }

        $captured[] = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
    });

    $act();

    return $captured;
}

/**
 * @param  array{sql: string, bindings: array<int, mixed>}  $query
 */
function paymentsPlan(array $query, string $table): object
{
    $plan = array_values(array_filter(DB::select('EXPLAIN '.$query['sql'], $query['bindings']), fn (object $row) => $row->table === $table));
    expect($plan)->toHaveCount(1, 'EXPLAIN '.$query['sql']);

    return $plan[0];
}

/**
 * Two-leg groups between users and the platform wallet.
 */
function paymentsPlanLedgerRows(int $groups, int $userId): void
{
    $platform = WF::platform();
    $others = collect(range(1, 9))->map(fn () => PF::tierOne()->id)->push($userId)->all();
    $rows = [];

    foreach (range(1, $groups) as $i) {
        $wallet = $others[$i % 10];
        $group = strtolower((string) Str::ulid());
        $at = now()->subMinutes($groups - $i)->format('Y-m-d H:i:s');

        foreach ([[$wallet, 100], [$platform->id, -100]] as $n => [$owner, $amount]) {
            $rows[] = [
                'group_ulid' => $group, 'wallet_user_id' => $owner, 'type' => 'adjustment', 'bucket' => 'available',
                'amount' => $amount, 'balance_after' => 100, 'reason' => 'Plan rows', 'idempotency_key' => "pay-plan-{$i}-{$n}", 'created_at' => $at,
            ];
        }
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('ledger_entries')->insert($chunk);
    }

    DB::statement('ANALYZE TABLE ledger_entries');
}

it('lists a wallet\'s history groups newest first through ledger_entries(wallet_user_id, group_ulid), without a filesort', function () {
    $user = PF::tierOne();
    paymentsPlanLedgerRows(800, $user->id);

    $queries = paymentsPlanCapture('ledger_entries', fn () => PF::history($user)->assertOk());

    expect($queries)->not->toBeEmpty();
    $first = paymentsPlan($queries[0], 'ledger_entries');
    expect(paymentsPlanIndexColumns('ledger_entries', $first->key))->toBe(['wallet_user_id', 'group_ulid'])
        ->and((string) $first->Extra)->not->toContain('filesort');

    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'ledger_entries');
        expect($plan->type)->not->toBe('ALL', $query['sql'])
            ->and($plan->key)->not->toBeNull($query['sql']);
    }
});

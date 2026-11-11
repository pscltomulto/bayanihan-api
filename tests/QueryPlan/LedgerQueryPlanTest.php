<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plans of the console ledger page (8b fix round 1, E8): the daily totals
| range over ledger_entries(created_at, type), and a wallet's group list
| (the platform wallet's included, which has a leg in most groups) walks
| ledger_entries(wallet_user_id, group_ulid) newest first with no filesort.
| SQL is captured from GET /admin/ledger, then EXPLAINed with its bindings.
*/

beforeEach(function () {
    W::boot();
    $this->admin = AF::staff('admin');
});

/**
 * Two-leg groups between users and the platform wallet over the last 60 days.
 */
function ledgerPlanRows(int $groups): void
{
    $platform = WF::platform();
    $users = collect(range(1, 10))->map(fn () => T::poster(0));
    $rows = [];

    foreach (range(1, $groups) as $i) {
        $user = $users[$i % 10];
        $at = now()->subDays($i % 60)->subMinutes($i)->format('Y-m-d H:i:s');
        $group = strtolower((string) Str::ulid());

        foreach ([[$user->id, 100], [$platform->id, -100]] as $n => [$wallet, $amount]) {
            $rows[] = [
                'group_ulid' => $group, 'wallet_user_id' => $wallet, 'type' => 'adjustment', 'bucket' => 'available',
                'amount' => $amount, 'balance_after' => 100, 'reason' => 'Plan rows', 'idempotency_key' => "plan-{$i}-{$n}", 'created_at' => $at,
            ];
        }
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('ledger_entries')->insert($chunk);
    }

    DB::statement('ANALYZE TABLE ledger_entries');
}

/**
 * @return list<array{sql: string, bindings: array<int, mixed>}>
 */
function ledgerPlanQueries(string $uri, string $needle): array
{
    $captured = [];
    DB::listen(function (QueryExecuted $executed) use (&$captured, $needle) {
        if (str_contains($executed->sql, 'from `ledger_entries`') && str_contains($executed->sql, $needle)) {
            $captured[] = ['sql' => $executed->sql, 'bindings' => $executed->bindings];
        }
    });

    AF::get(test()->admin, $uri)->assertOk();

    return $captured;
}

function ledgerPlan(array $query): object
{
    $plan = array_values(array_filter(DB::select('EXPLAIN '.$query['sql'], $query['bindings']), fn (object $row) => $row->table === 'ledger_entries'));
    expect($plan)->toHaveCount(1);

    return $plan[0];
}

it('sums the daily totals through ledger_entries(created_at, type)', function () {
    ledgerPlanRows(600);

    $queries = ledgerPlanQueries('/admin/ledger', 'CONVERT_TZ');

    expect($queries)->toHaveCount(1);
    $plan = ledgerPlan($queries[0]);
    expect($plan->key)->toBe('ledger_entries_created_at_type_index')
        ->and($plan->type)->toBe('range');
});

it('lists the platform wallet\'s groups newest first through ledger_entries(wallet_user_id, group_ulid), without a filesort', function () {
    ledgerPlanRows(600);

    $queries = ledgerPlanQueries('/admin/ledger?user='.WF::platform()->ulid, 'distinct');

    expect($queries)->toHaveCount(1);
    $plan = ledgerPlan($queries[0]);
    expect($plan->key)->toBe('ledger_entries_wallet_user_id_group_ulid_index')
        ->and((string) $plan->Extra)->not->toContain('filesort');
});

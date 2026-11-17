<?php

use App\Enums\PaymentProvider;
use App\Jobs\DispatchRequestedCashOuts;
use App\Jobs\ExpireCashIns;
use App\Jobs\RefundFailedPayouts;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\CashOut;
use App\Payments\SettlementReport;
use App\Services\SettlementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;

/*
| Plans of the Phase 9 reads (plan tasks 4 and 11). SQL is captured from the
| real endpoint or job, then EXPLAINed with its bindings. Indexes are matched
| by their columns (information_schema), not by name. 9b adds the fast
| cash-out lookup (cash_ins(user_id, status, paid_at), plan task 13) and the
| two settlement-day reads (cash_ins(paid_at), cash_outs(paid_at), task 14).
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

// --- plan task 11: the cash-in cap, the cash-out day, expiry, the sweeper, auto-refund ----

/**
 * Raw cash-ins across $users users and the last 30 days, mostly paid.
 *
 * @param  list<int>  $users
 */
function paymentsPlanCashIns(array $users, int $count, ?Closure $row = null): void
{
    $rows = [];

    foreach (range(1, $count) as $i) {
        $at = now()->subDays($i % 30)->subMinutes($i)->format('Y-m-d H:i:s');
        $status = $i % 50 === 0 ? 'pending' : ($i % 7 === 0 ? 'expired' : 'paid');
        $rows[] = ($row ?? fn (array $r) => $r)([
            'ulid' => strtolower((string) Str::ulid()), 'user_id' => $users[$i % count($users)], 'points' => 100, 'amount_charged_centavos' => 10250,
            'provider' => 'fake', 'channel' => 'gcash', 'provider_ref' => "fake_chk_plan_{$i}", 'status' => $status,
            'paid_at' => $status === 'paid' ? $at : null, 'expires_at' => $at, 'request_key' => "plan-cash-in-{$i}", 'created_at' => $at, 'updated_at' => $at,
        ], $i);
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('cash_ins')->insert($chunk);
    }

    DB::statement('ANALYZE TABLE cash_ins');
}

/**
 * Raw cash-outs across the users' accounts over the last 30 days, mostly paid.
 *
 * @param  array<int, int>  $accounts  user id => payout account id
 */
function paymentsPlanCashOuts(array $accounts, int $count, ?Closure $row = null): void
{
    $rows = [];
    $users = array_keys($accounts);

    foreach (range(1, $count) as $i) {
        $user = $users[$i % count($users)];
        $at = now()->subDays($i % 30)->subMinutes($i)->format('Y-m-d H:i:s');
        $rows[] = ($row ?? fn (array $r) => $r)([
            'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user, 'payout_account_id' => $accounts[$user], 'channel' => 'gcash',
            'account_number' => PF::NUMBER, 'account_name' => 'Rosa Maria Dumaguete', 'points' => 1000, 'fee' => 15, 'net_amount' => 985,
            'provider' => 'fake', 'status' => 'paid', 'retry_count' => 0, 'paid_at' => $at, 'failed_at' => null, 'request_key' => "plan-cash-out-{$i}", 'created_at' => $at, 'updated_at' => $at,
        ], $i);
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('cash_outs')->insert($chunk);
    }

    DB::statement('ANALYZE TABLE cash_outs');
}

it('checks the daily cash-in cap through an index on cash_ins led by user_id', function () {
    $user = PF::tierOne();
    $others = collect(range(1, 19))->map(fn () => PF::tierOne()->id)->push($user->id)->all();
    paymentsPlanCashIns($others, 1000);
    RecordingGateway::install();

    $queries = paymentsPlanCapture('cash_ins', fn () => PF::cashIn($user, 100)->assertCreated(), ['select', 'sum(']);

    expect($queries)->not->toBeEmpty();
    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'cash_ins');
        expect($plan->type)->not->toBe('ALL', $query['sql'])
            ->and(paymentsPlanIndexColumns('cash_ins', $plan->key)[0] ?? null)->toBe('user_id', $query['sql']);
    }
});

it('counts the user\'s cash-outs of the day through cash_outs(user_id, created_at)', function () {
    Queue::fake();
    [$user, $account] = PF::tierTwoWithAccount(5000);
    $accounts = [$user->id => $account->id];
    foreach (range(1, 19) as $n) {
        [$other, $otherAccount] = PF::tierTwoWithAccount(0, '0917'.str_pad((string) $n, 7, '0', STR_PAD_LEFT));
        $accounts[$other->id] = $otherAccount->id;
    }
    paymentsPlanCashOuts($accounts, 1000, fn (array $r) => $r['user_id'] === $user->id ? array_merge($r, ['created_at' => now()->subDays(2)->format('Y-m-d H:i:s')]) : $r);

    $queries = paymentsPlanCapture('cash_outs', fn () => PF::cashOut($user, 1000, $account)->assertCreated(), ['select', 'count(']);

    expect($queries)->not->toBeEmpty();
    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'cash_outs');
        expect(paymentsPlanIndexColumns('cash_outs', $plan->key))->toBe(['user_id', 'created_at'], $query['sql'])
            ->and($plan->type)->toBe('range');
    }
});

it('finds stale checkouts for the expiry job through cash_ins(status, expires_at)', function () {
    $users = collect(range(1, 20))->map(fn () => PF::tierOne()->id)->all();
    paymentsPlanCashIns($users, 1500);

    $queries = paymentsPlanCapture('cash_ins', fn () => app()->call([new ExpireCashIns, 'handle']), ['expires_at']);

    expect($queries)->not->toBeEmpty();
    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'cash_ins');
        expect(paymentsPlanIndexColumns('cash_ins', $plan->key))->toBe(['status', 'expires_at'], $query['sql'])
            ->and($plan->type)->toBe('range');
    }
});

it('finds unprocessed webhooks for the sweeper through payment_webhooks(processed_at, created_at)', function () {
    $rows = [];
    foreach (range(1, 1500) as $i) {
        $at = now()->subMinutes($i)->format('Y-m-d H:i:s');
        $rows[] = [
            'provider' => 'fake', 'event_id' => "evt_fake_plan_{$i}", 'event_type' => 'refund.created', 'signature_valid' => true,
            'payload' => '{"id":"evt_fake_plan_'.$i.'","type":"refund.created","data":{}}', 'processed_at' => $i % 100 === 0 ? null : $at,
            'attempts' => 0, 'created_at' => $at,
        ];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('payment_webhooks')->insert($chunk);
    }
    DB::statement('ANALYZE TABLE payment_webhooks');

    $queries = paymentsPlanCapture('payment_webhooks', fn () => app()->call([new ReprocessPaymentWebhooks, 'handle']), ['select', 'processed_at']);

    expect($queries)->not->toBeEmpty();
    $plan = paymentsPlan($queries[0], 'payment_webhooks');
    expect(paymentsPlanIndexColumns('payment_webhooks', $plan->key))->toBe(['processed_at', 'created_at'])
        ->and($plan->type)->not->toBe('ALL');
});

it('finds failed payouts due for refund through cash_outs(status, failed_at)', function () {
    $accounts = [];
    foreach (range(1, 20) as $n) {
        [$user, $account] = PF::tierTwoWithAccount(0, '0918'.str_pad((string) $n, 7, '0', STR_PAD_LEFT));
        $accounts[$user->id] = $account->id;
    }
    paymentsPlanCashOuts($accounts, 1500, fn (array $r, int $i) => $i % 200 === 0 ? array_merge($r, ['status' => 'failed', 'paid_at' => null, 'failed_at' => now()->subHours(2)->format('Y-m-d H:i:s')]) : $r);

    $queries = paymentsPlanCapture('cash_outs', fn () => app()->call([new RefundFailedPayouts, 'handle']), ['select', 'failed_at']);

    expect($queries)->not->toBeEmpty();
    $plan = paymentsPlan($queries[0], 'cash_outs');
    expect(paymentsPlanIndexColumns('cash_outs', $plan->key))->toBe(['status', 'failed_at'])
        ->and($plan->type)->toBe('range');
});

it('finds cash-outs still requested for the dispatch sweeper through cash_outs(status, created_at)', function () {
    Queue::fake();
    $accounts = [];
    foreach (range(1, 20) as $n) {
        [$user, $account] = PF::tierTwoWithAccount(0, '0919'.str_pad((string) $n, 7, '0', STR_PAD_LEFT));
        $accounts[$user->id] = $account->id;
    }
    paymentsPlanCashOuts($accounts, 1500, fn (array $r, int $i) => $i % 200 === 0 ? array_merge($r, ['status' => 'requested', 'paid_at' => null]) : $r);

    $queries = paymentsPlanCapture('cash_outs', fn () => app()->call([new DispatchRequestedCashOuts, 'handle']), ['select', 'created_at']);

    expect($queries)->not->toBeEmpty();
    $plan = paymentsPlan($queries[0], 'cash_outs');
    expect(paymentsPlanIndexColumns('cash_outs', $plan->key))->toBe(['status', 'created_at'])
        ->and($plan->type)->toBeIn(['ref', 'range']);
});

it('continues the dispatch sweeper after its cursor through cash_outs(status, created_at)', function () {
    Queue::fake();
    $accounts = [];
    foreach (range(1, 20) as $n) {
        [$user, $account] = PF::tierTwoWithAccount(0, '0919'.str_pad((string) $n, 7, '0', STR_PAD_LEFT));
        $accounts[$user->id] = $account->id;
    }
    paymentsPlanCashOuts($accounts, 1500, fn (array $r, int $i) => $i % 200 === 0 ? array_merge($r, ['status' => 'requested', 'paid_at' => null]) : $r);
    Cache::put('cash-outs:dispatch-requested:cursor', [now()->subDays(20)->format('Y-m-d H:i:s'), 1]);

    $queries = paymentsPlanCapture('cash_outs', fn () => app()->call([new DispatchRequestedCashOuts, 'handle']), ['select', 'created_at', '`id` >']);

    expect($queries)->not->toBeEmpty();
    $plan = paymentsPlan($queries[0], 'cash_outs');
    expect(paymentsPlanIndexColumns('cash_outs', $plan->key))->toBe(['status', 'created_at'])
        ->and($plan->type)->toBe('range');
});

it('lists stuck payouts for staff through an index led by cash_outs.status', function () {
    $accounts = [];
    foreach (range(1, 20) as $n) {
        [$user, $account] = PF::tierTwoWithAccount(0, '0920'.str_pad((string) $n, 7, '0', STR_PAD_LEFT));
        $accounts[$user->id] = $account->id;
    }
    paymentsPlanCashOuts($accounts, 1500, fn (array $r, int $i) => array_merge($r, ['outcome_unknown' => false, 'attempted_at' => $r['created_at']], $i % 200 === 0 ? ['status' => 'processing', 'paid_at' => null, 'outcome_unknown' => true, 'attempted_at' => now()->subHours(5)->format('Y-m-d H:i:s')] : []));

    $queries = paymentsPlanCapture('cash_outs', fn () => CashOut::stuckPayouts()->get(), ['select', 'attempted_at']);

    expect($queries)->not->toBeEmpty();
    $plan = paymentsPlan($queries[0], 'cash_outs');
    expect(paymentsPlanIndexColumns('cash_outs', $plan->key)[0] ?? null)->toBe('status')
        ->and($plan->type)->toBeIn(['ref', 'range']);
});

// --- 9b (plan tasks 13 and 14) ----------------------------------------------------------

it('looks up the fast cash-in → cash-out rule through cash_ins(user_id, status, paid_at)', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $others = collect(range(1, 19))->map(fn () => PF::tierOne()->id)->push($user->id)->all();
    paymentsPlanCashIns($others, 1500);
    RecordingGateway::install();

    $queries = paymentsPlanCapture('cash_ins', fn () => PF::cashOut($user, 1000, $account)->assertCreated(), ['select', 'paid_at']);

    expect($queries)->not->toBeEmpty('The cash-out request read no cash_ins by paid_at');
    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'cash_ins');
        expect(paymentsPlanIndexColumns('cash_ins', $plan->key))->toBe(['user_id', 'status', 'paid_at'], $query['sql'])
            ->and($plan->type)->toBe('range');
    }
});

it('sums the worker earnings for the fast cash-out rule through ledger_entries(wallet_user_id, created_at) (fix round 1, J8)', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    paymentsPlanLedgerRows(800, $user->id);
    PF::fundHoursAgo($user, 1500, 2);
    RecordingGateway::install();

    $queries = paymentsPlanCapture('ledger_entries', fn () => PF::cashOut($user->fresh(), 1000, $account)->assertCreated(), ['sum(', 'created_at']);

    expect($queries)->toHaveCount(1, 'The cash-out request summed no worker earnings');
    $plan = paymentsPlan($queries[0], 'ledger_entries');
    expect(paymentsPlanIndexColumns('ledger_entries', $plan->key))->toBe(['wallet_user_id', 'created_at'], $queries[0]['sql'])
        ->and($plan->type)->toBe('range');
});

it('reads a settlement day\'s cash-ins through cash_ins(paid_at)', function () {
    $users = collect(range(1, 20))->map(fn () => PF::tierOne()->id)->all();
    paymentsPlanCashIns($users, 1500);
    RecordingGateway::install()->report = new SettlementReport([]);
    $day = CarbonImmutable::now('Asia/Manila')->subDays(3)->startOfDay();

    $queries = paymentsPlanCapture('cash_ins', fn () => app(SettlementService::class)->compare(PaymentProvider::Fake, $day), ['select', 'paid_at']);

    expect($queries)->not->toBeEmpty();
    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'cash_ins');
        expect(paymentsPlanIndexColumns('cash_ins', $plan->key)[0] ?? null)->toBe('paid_at', $query['sql'])
            ->and($plan->type)->toBe('range');
    }
});

it('reads a settlement day\'s cash-outs through cash_outs(paid_at)', function () {
    $accounts = [];
    foreach (range(1, 20) as $n) {
        [$user, $account] = PF::tierTwoWithAccount(0, '0921'.str_pad((string) $n, 7, '0', STR_PAD_LEFT));
        $accounts[$user->id] = $account->id;
    }
    paymentsPlanCashOuts($accounts, 1500);
    RecordingGateway::install()->report = new SettlementReport([]);
    $day = CarbonImmutable::now('Asia/Manila')->subDays(3)->startOfDay();

    $queries = paymentsPlanCapture('cash_outs', fn () => app(SettlementService::class)->compare(PaymentProvider::Fake, $day), ['select', 'paid_at']);

    expect($queries)->not->toBeEmpty();
    foreach ($queries as $query) {
        $plan = paymentsPlan($query, 'cash_outs');
        expect(paymentsPlanIndexColumns('cash_outs', $plan->key)[0] ?? null)->toBe('paid_at', $query['sql'])
            ->and($plan->type)->toBe('range');
    }
});

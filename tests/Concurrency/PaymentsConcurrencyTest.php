<?php

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Jobs\ProcessCashOut;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\LedgerEntry;
use App\Models\PayoutAccount;
use App\Models\Task;
use App\Models\Wallet;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;

/*
| Plan task 11: the Phase 9 races, each run by separate PHP processes
| (tests/Support/task-op.php) released together after they all booted, and
| required to overlap on their first row lock (TaskRace::overlapping).
|
| Children run with payments live on the fake driver and the test webhook
| secret. Webhook children process the event in the request (sync queue);
| cash-out children queue ProcessCashOut on the database queue, so no payout
| runs inside the race unless the race is about the payout itself
| (process-cash-out, with the RecordingGateway in the child).
*/

beforeEach(fn () => PF::boot());

/**
 * @param  array<string, string>  $extra
 * @return array<string, string>
 */
function paymentRaceEnv(array $extra = []): array
{
    return $extra + [
        'PAYMENTS_LIVE' => 'true',
        'PAYMENTS_DRIVER' => 'fake',
        'FAKE_GATEWAY_WEBHOOK_SECRET' => PF::SECRET,
        'PUSH_DRIVER' => 'log',
    ];
}

function paymentReset(): Closure
{
    return fn () => test()->truncateTablesForAllConnections();
}

/**
 * task-op arguments for one signed checkout or payout event.
 *
 * @param  array<string, mixed>  $data
 * @return list<string>
 */
function webhookOp(string $type, array $data, ?string $id = null): array
{
    [$raw, $signature] = PF::fakeWebhook($type, $data, id: $id);

    return ['webhook', '-', base64_encode($raw), base64_encode($signature)];
}

function checkoutPaidOp(CashIn $cashIn, ?string $id = null): array
{
    return webhookOp('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos, 'channel' => 'gcash'], $id);
}

function cashOutOp(string $token, int $points, PayoutAccount $account): array
{
    return ['cash-out', $token, base64_encode((string) json_encode(['points' => $points, 'payout_account' => $account->ulid])), PF::key()];
}

function creditGroups(CashIn $cashIn): int
{
    return LedgerEntry::query()->where('cash_in_id', $cashIn->id)->distinct()->count('group_ulid');
}

function settlementGroups(CashOut $cashOut): int
{
    return LedgerEntry::query()->where('cash_out_id', $cashOut->id)->whereIn('type', ['cash_out_fee', 'cash_out_reversal'])->distinct()->count('group_ulid');
}

// --- cash-in crediting ------------------------------------------------------------------

it('credits once when the same event arrives twice at once', function () {
    [$cashIn, $results] = TaskRace::overlapping(function () {
        $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
        $op = checkoutPaidOp($cashIn, 'evt_fake_same_event_race');

        return [$cashIn, [$op, $op], [paymentRaceEnv(), paymentRaceEnv()]];
    }, paymentReset());

    expect(array_column($results, 'status'))->each->toBe(200)
        ->and($cashIn->fresh()->status)->toBe(CashInStatus::Paid)
        ->and(creditGroups($cashIn))->toBe(1)
        ->and(Wallet::query()->findOrFail($cashIn->user_id)->available)->toBe(500);
    PF::assertLedgerClean();
})->repeat(3);

it('credits once when two events with different ids for one checkout arrive at once', function () {
    [$cashIn, $results] = TaskRace::overlapping(function () {
        $cashIn = PF::pendingCashIn(PF::tierOne(), 500);

        return [$cashIn, [checkoutPaidOp($cashIn), checkoutPaidOp($cashIn)], [paymentRaceEnv(), paymentRaceEnv()]];
    }, paymentReset());

    expect(array_column($results, 'status'))->each->toBe(200)
        ->and(creditGroups($cashIn))->toBe(1)
        ->and(Wallet::query()->findOrFail($cashIn->user_id)->available)->toBe(500);
    PF::assertLedgerClean();
})->repeat(3);

it('ends paid with one credit when a paid event races the expiry job', function () {
    [$cashIn, $results] = TaskRace::overlapping(function () {
        $cashIn = PF::pendingCashIn(PF::tierOne(), 500, ['expires_at' => now()->subMinutes(30)]);

        return [$cashIn, [checkoutPaidOp($cashIn), ['job-expire-cash-ins', '-', '-']], [paymentRaceEnv(), paymentRaceEnv()]];
    }, paymentReset());

    expect($results[0]['status'])->toBe(200)
        ->and($cashIn->fresh()->status)->toBe(CashInStatus::Paid)
        ->and(creditGroups($cashIn))->toBe(1);
    PF::assertLedgerClean();
})->repeat(3);

// --- cash-out requests ------------------------------------------------------------------

it('lets one of two cash-outs with different keys through on one day; the other gets LIMIT_REACHED', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(3000);
        $token = AuthFixtures::token($user);

        return [$user, [cashOutOp($token, 1000, $account), cashOutOp($token, 1000, $account)], [paymentRaceEnv(['QUEUE_CONNECTION' => 'database']), paymentRaceEnv(['QUEUE_CONNECTION' => 'database'])]];
    }, paymentReset());

    $codes = array_map(fn ($r) => $r['status'] === 201 ? 'created' : $r['code'], $results);
    sort($codes);
    expect($codes)->toBe(['LIMIT_REACHED', 'created'])
        ->and(CashOut::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(Wallet::query()->findOrFail($user->id)->pending_cash_out)->toBe(1000);
    PF::assertLedgerClean();
})->repeat(3);

it('never spends the same points twice when a cash-out races posting a task', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(1000);
        $token = AuthFixtures::token($user);
        $task = base64_encode((string) json_encode(T::payload(['points' => 300])));

        return [$user, [cashOutOp($token, 1000, $account), ['post', $token, $task, PF::key()]], [paymentRaceEnv(['QUEUE_CONNECTION' => 'database']), paymentRaceEnv(['QUEUE_CONNECTION' => 'database'])]];
    }, paymentReset());

    $wallet = Wallet::query()->findOrFail($user->id);
    $succeeded = array_filter($results, fn ($r) => $r['ok']);
    expect($succeeded)->toHaveCount(1)
        ->and($wallet->available + $wallet->locked + $wallet->pending_cash_out)->toBe(1000)
        ->and(CashOut::query()->count() + Task::query()->count())->toBe(1);
    PF::assertLedgerClean();
})->repeat(3);

it('either refuses a cash-out racing a freeze with CASH_OUT_FROZEN or holds it at the payout', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(2000);

        return [$user, [
            cashOutOp(AuthFixtures::token($user), 1000, $account),
            ['admin-freeze-cash-out', (string) AF::staff('admin')->id, (string) $user->id],
        ], [paymentRaceEnv(['QUEUE_CONNECTION' => 'database']), paymentRaceEnv()]];
    }, paymentReset());

    expect($results[1]['ok'])->toBeTrue();
    $cashOut = CashOut::query()->where('user_id', $user->id)->first();

    if ($cashOut === null) {
        expect($results[0]['code'])->toBe('CASH_OUT_FROZEN')
            ->and(Wallet::query()->findOrFail($user->id)->available)->toBe(2000);
    } else {
        $gateway = RecordingGateway::install();
        app()->call([new ProcessCashOut($cashOut), 'handle']);
        expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
            ->and($gateway->payouts)->toBe([]);
    }
    PF::assertLedgerClean();
})->repeat(3);

// --- payouts ----------------------------------------------------------------------------

it('holds the payout when the freeze wins the wallet lock and sends it when the claim wins (Q7 note)', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(2000);
        $cashOut = PF::requestedCashOut($user, $account, 1000);

        return [$cashOut, [
            ['process-cash-out', '-', (string) $cashOut->id],
            ['admin-freeze-cash-out', (string) AF::staff('admin')->id, (string) $user->id],
        ], [paymentRaceEnv(['PAYMENT_OP_RECORDING' => '1', 'QUEUE_CONNECTION' => 'database']), paymentRaceEnv()]];
    }, paymentReset());

    $cashOut = $cashOut->fresh();
    expect($results[1]['ok'])->toBeTrue()
        ->and(Wallet::query()->findOrFail($cashOut->user_id)->cash_out_frozen)->toBeTrue();

    if ($cashOut->status === CashOutStatus::Held) {
        expect($results[0]['value'])->toBe(0)
            ->and($cashOut->held_reason)->toBe('frozen');
    } else {
        expect($cashOut->status)->toBe(CashOutStatus::Processing)
            ->and($results[0]['value'])->toBe(1);
    }
    expect(Wallet::query()->findOrFail($cashOut->user_id)->pending_cash_out)->toBe(1000);
    PF::assertLedgerClean();
})->repeat(3);

it('sends one payout when two workers run the job for one cash-out', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(2000);
        $cashOut = PF::requestedCashOut($user, $account, 1000);
        $op = ['process-cash-out', '-', (string) $cashOut->id];
        $env = paymentRaceEnv(['PAYMENT_OP_RECORDING' => '1', 'QUEUE_CONNECTION' => 'database']);

        return [$cashOut, [$op, $op], [$env, $env]];
    }, paymentReset());

    expect(array_sum(array_column($results, 'value')))->toBe(1)
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Processing);
    PF::assertLedgerClean();
})->repeat(3);

it('settles a failed payout once when a late payout.paid races the auto-refund', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(2000);
        $cashOut = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, [
            'provider_ref' => 'rec_po_race_refund', 'failed_at' => now()->subHours(25), 'failure_reason' => 'timeout_upstream', 'attempt' => 1,
        ]);

        return [$cashOut, [
            webhookOp('payout.paid', ['ref' => 'rec_po_race_refund', 'amount_centavos' => 98500]),
            ['job-refund-failed-payouts', '-', '-'],
        ], [paymentRaceEnv(), paymentRaceEnv()]];
    }, paymentReset());

    $cashOut = $cashOut->fresh();
    expect($results[0]['status'])->toBe(200)
        ->and(settlementGroups($cashOut))->toBe(1)
        ->and($cashOut->status)->toBeIn([CashOutStatus::Paid, CashOutStatus::Reversed])
        ->and(Wallet::query()->findOrFail($cashOut->user_id)->pending_cash_out)->toBe(0);

    if ($cashOut->status === CashOutStatus::Reversed) {
        expect(Wallet::query()->findOrFail($cashOut->user_id)->available)->toBe(2000);
    } else {
        expect(Wallet::query()->findOrFail($cashOut->user_id)->available)->toBe(1000);
    }
    PF::assertLedgerClean();
})->repeat(3);

// --- payout accounts --------------------------------------------------------------------

it('leaves exactly one default when two accounts are made default at once', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        $user = PF::tierTwo();
        $a = PF::account($user, '09171234561');
        $b = PF::account($user, '09171234562');
        $token = AuthFixtures::token($user);

        return [$user, [['make-default', $token, $a->ulid], ['make-default', $token, $b->ulid]], [paymentRaceEnv(), paymentRaceEnv()]];
    }, paymentReset());

    expect(PayoutAccount::query()->where('user_id', $user->id)->where('is_default', true)->count())->toBe(1)
        ->and(array_filter($results, fn ($r) => $r['status'] >= 500))->toBe([]);
})->repeat(3);

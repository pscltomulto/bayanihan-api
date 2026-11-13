<?php

use App\Enums\CashOutStatus;
use App\Exceptions\Domain\CashOutFrozen;
use App\Jobs\ProcessCashOut;
use App\Jobs\RefundFailedPayouts;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Admin\FraudService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures;

/*
| Plan task 9 (Q7, Q8, D1, D7, BUILD_PLAN "freeze under the wallet lock"): the
| payout job, payout events, definite failure, unknown outcome and auto-refund.
|
| Contract assumed:
|   new ProcessCashOut(CashOut) (ShouldBeUnique) — handle(): claim (lock cash-out; only requested,
|     or processing with outcome_unknown for a resend; WalletService::lockForPayout — frozen →
|     held with held_reason frozen, no send) → processing, attempted_at → commit → sendPayout with
|     key "payout:{ulid}:{attempt}" outside any transaction → result:
|       paid → paid + completion group; accepted → provider_ref stored, wait for the event;
|       unknown (or an exception) → outcome_unknown, same key next run, never auto-refunded;
|       failed → failed, failed_at, failure_reason, attempt + 1, points stay pending.
|   payout.paid → complete (processing|failed → paid, cash_out_paid notice);
|   payout.failed → fail; payout.paid for a reversed cash-out → error "paid_after_refund", no row.
|   RefundFailedPayouts (hourly): failed with failed_at ≥ timers.failed_payout_refund_hours ago →
|     reversed, reversed_at, reversal group, cash_out_failed notice ("your points are back").
|   WalletService::lockForPayout(CashOut): Wallet — SELECT … FOR UPDATE on the wallet; throws
|     CashOutFrozen on a frozen wallet.
|   FraudService::unfreezeCashOut releases the user's held (frozen) cash-outs to requested and
|     queues ProcessCashOut for each after commit.
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    $this->gateway = RecordingGateway::install();
});

/**
 * @return array{0: User, 1: CashOut}
 */
function payoutCase(int $points = 1000, int $funds = 2000): array
{
    [$user, $account] = PF::tierTwoWithAccount($funds);

    return [$user, PF::requestedCashOut($user, $account, $points)];
}

function runPayout(CashOut $cashOut): void
{
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
}

function refundFailedPayouts(): void
{
    app()->call([new RefundFailedPayouts, 'handle']);
}

function assertCompletedOnce(User $user, CashOut $cashOut): void
{
    $cashOut = $cashOut->fresh();
    $completions = PF::groupsOfType($cashOut, ['cash_out_fee']);
    $platform = WF::platform();

    expect($cashOut->status)->toBe(CashOutStatus::Paid)
        ->and($cashOut->paid_at)->not->toBeNull()
        ->and($completions)->toHaveCount(1)
        ->and(PF::groupsOfType($cashOut, ['cash_out_reversal']))->toBe([])
        ->and(array_map(fn ($leg) => array_slice($leg, 0, 4), WF::legs($completions[0])))->toBe([
            ['cash_out', $user->id, 'pending_cash_out', -$cashOut->net_amount],
            ['cash_out_fee', $user->id, 'pending_cash_out', -$cashOut->fee],
            ['cash_out_fee', $platform->id, 'available', $cashOut->fee],
        ])
        ->and(WF::groupSum($completions[0]))->toBe(-$cashOut->net_amount)
        ->and(WF::wallet($user)->pending_cash_out)->toBe(0)
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(1);
    PF::assertLedgerClean();
}

// --- the happy paths --------------------------------------------------------------------

it('sends an accepted payout with key payout:{ulid}:0 outside any transaction and waits for the event', function () {
    $this->freezeSecond();
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_accepted_1'));
    $baseline = DB::transactionLevel();

    runPayout($cashOut);

    $cashOut = $cashOut->fresh();
    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0"])
        ->and(array_column($this->gateway->payouts, 'transaction_level'))->toBe([$baseline])
        ->and($cashOut->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->provider_ref)->toBe('rec_po_accepted_1')
        ->and($cashOut->attempted_at->equalTo(now()))->toBeTrue()
        ->and($cashOut->outcome_unknown)->toBeFalse()
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee', 'cash_out_reversal']))->toBe([]);
});

it('completes on the payout.paid event: −net and −fee from pending, +fee to the platform, one notice', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_paid_1'));
    runPayout($cashOut);

    PF::payoutEvent($cashOut->fresh())[0]->assertOk();

    assertCompletedOnce($user, $cashOut);
    expect(WF::wallet($user)->available)->toBe(1000);
});

it('leaves a payout.paid without an amount unprocessed for a retry, not closed as amount_mismatch', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_no_amount'));
    runPayout($cashOut);

    [$response, $eventId] = PF::event('payout.paid', ['ref' => 'rec_po_no_amount']);
    $response->assertOk();

    $webhook = PaymentWebhook::query()->where('event_id', $eventId)->sole();
    expect($webhook->processed_at)->toBeNull()
        ->and($webhook->attempts)->toBe(1)
        ->and($webhook->error)->not->toBe('amount_mismatch')
        ->and($webhook->error)->toContain('without an amount')
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee', 'cash_out_reversal']))->toBe([])
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
});

it('changes nothing when the payout.paid event arrives again or with another id', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_paid_2'));
    runPayout($cashOut);
    [, $id] = PF::payoutEvent($cashOut->fresh());
    $before = PF::state();

    PF::payoutEvent($cashOut->fresh(), id: $id)[0]->assertOk();
    PF::payoutEvent($cashOut->fresh())[0]->assertOk();

    expect(WF::state()['rows'])->toBe($before['rows'])
        ->and(WF::state()['wallets'])->toBe($before['wallets']);
    assertCompletedOnce($user, $cashOut);
});

it('completes at once when the provider answers paid', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::paid('rec_po_direct'));

    runPayout($cashOut);

    assertCompletedOnce($user, $cashOut);
});

it('sends once when the job runs twice', function () {
    [, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted());

    runPayout($cashOut);
    runPayout($cashOut);

    expect($this->gateway->payouts)->toHaveCount(1);
});

it('is unique per cash-out on the queue', function () {
    [, $cashOut] = payoutCase();

    expect(new ProcessCashOut($cashOut))->toBeInstanceOf(ShouldBeUnique::class);
});

it('sends nothing for a cash-out that is :dataset', function (CashOutStatus $status) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn($status, $user, $account, 1000);

    runPayout($cashOut);

    expect($this->gateway->payouts)->toBe([])
        ->and($cashOut->fresh()->status)->toBe($status);
})->with(fn () => [CashOutStatus::Held, CashOutStatus::Failed, CashOutStatus::Paid, CashOutStatus::Reversed, CashOutStatus::Processing]);

// --- definite failure and the auto-refund (Q8) ------------------------------------------

it('records a definite failure and keeps the points pending: failed, failed_at, reason, attempt + 1, no group', function () {
    $this->freezeSecond();
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::failed('account_invalid'));
    $rows = WF::state()['rows'];

    runPayout($cashOut);

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Failed)
        ->and($cashOut->failed_at->equalTo(now()))->toBeTrue()
        ->and($cashOut->failure_reason)->toBe('account_invalid')
        ->and($cashOut->attempt)->toBe(1)
        ->and($cashOut->outcome_unknown)->toBeFalse()
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000)
        ->and(WF::state()['rows'])->toBe($rows)
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(0);
    PF::assertLedgerClean();
});

it('fails an accepted payout on the payout.failed event', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_failed_later'));
    runPayout($cashOut);

    PF::payoutEvent($cashOut->fresh(), 'payout.failed', 'account_closed')[0]->assertOk();

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Failed)
        ->and($cashOut->failure_reason)->toBe('account_closed')
        ->and($cashOut->attempt)->toBe(1)
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
});

it('refunds a definite failure automatically 24 hours later, not a minute before', function () {
    $this->freezeSecond();
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::failed());
    runPayout($cashOut);

    $this->travel(23 * 60 + 59)->minutes();
    refundFailedPayouts();
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed);

    $this->travel(1)->minutes();
    refundFailedPayouts();

    $cashOut = $cashOut->fresh();
    $reversals = PF::groupsOfType($cashOut, ['cash_out_reversal']);
    expect($cashOut->status)->toBe(CashOutStatus::Reversed)
        ->and($cashOut->reversed_at)->not->toBeNull()
        ->and($reversals)->toHaveCount(1)
        ->and(WF::groupSum($reversals[0]))->toBe(0)
        ->and(array_map(fn ($leg) => array_slice($leg, 0, 4), WF::legs($reversals[0])))->toBe([
            ['cash_out_reversal', $user->id, 'pending_cash_out', -1000],
            ['cash_out_reversal', $user->id, 'available', 1000],
        ])
        ->and(PF::balances($user))->toBe(['available' => 2000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and(A::noticeCount($user, 'cash_out_failed'))->toBe(1);
    PF::assertLedgerClean();
});

it('changes nothing when the auto-refund runs again', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::failed());
    runPayout($cashOut);
    $this->travel(25)->hours();
    refundFailedPayouts();
    $before = PF::state();

    refundFailedPayouts();

    expect(PF::state())->toBe($before)
        ->and(A::noticeCount($user, 'cash_out_failed'))->toBe(1);
});

it('reads the auto-refund delay from timers.failed_payout_refund_hours', function () {
    WorkFixtures::setSetting('timers', 'failed_payout_refund_hours', 2);
    [, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::failed());
    runPayout($cashOut);

    $this->travel(2)->hours();
    refundFailedPayouts();

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed);
});

it('rolls back the refund and its reversal together when it fails after the ledger write', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::failed());
    runPayout($cashOut);
    $this->travel(25)->hours();
    $before = PF::state();
    PF::failAfterSql('/^insert into `ledger_entries`/');

    try {
        refundFailedPayouts();
    } catch (RuntimeException) {
    }

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed)
        ->and(PF::state())->toBe($before)
        ->and(A::noticeCount($user, 'cash_out_failed'))->toBe(0);

    refundFailedPayouts();
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed);
    PF::assertLedgerClean();
});

it('completes a failed cash-out not yet refunded when a late payout.paid arrives', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_late'));
    runPayout($cashOut);
    PF::payoutEvent($cashOut->fresh(), 'payout.failed', 'timeout_upstream');
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed);

    PF::payoutEvent($cashOut->fresh())[0]->assertOk();

    assertCompletedOnce($user, $cashOut);
    $this->travel(25)->hours();
    refundFailedPayouts();
    assertCompletedOnce($user, $cashOut);
});

it('records a payout.paid for a refunded cash-out as paid_after_refund and writes no row', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_after_refund'));
    runPayout($cashOut);
    PF::payoutEvent($cashOut->fresh(), 'payout.failed', 'account_invalid');
    $this->travel(25)->hours();
    refundFailedPayouts();
    $before = PF::state();

    PF::payoutEvent($cashOut->fresh())[0]->assertOk();

    $webhook = PaymentWebhook::query()->latest('id')->first();
    expect($webhook->error)->toBe('paid_after_refund')
        ->and($webhook->processed_at)->not->toBeNull()
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Reversed)
        ->and(PF::state()['rows'])->toBe($before['rows'])
        ->and(PF::state()['wallets'])->toBe($before['wallets'])
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toBe([]);
    PF::assertLedgerClean();
});

it('ignores a payout.failed after paid and keeps one settlement', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_ignored'));
    runPayout($cashOut);
    PF::payoutEvent($cashOut->fresh());

    PF::payoutEvent($cashOut->fresh(), 'payout.failed', 'account_invalid')[0]->assertOk();

    expect(PaymentWebhook::query()->latest('id')->first()->processed_at)->not->toBeNull();
    assertCompletedOnce($user, $cashOut);
});

it('rolls back a completion that fails after the ledger write; the sweeper completes it once', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_rollback'));
    runPayout($cashOut);
    PF::failAfterSql('/^insert into `ledger_entries`/');

    PF::payoutEvent($cashOut->fresh())[0]->assertOk();

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toBe([])
        ->and(A::noticeCount($user, 'cash_out_paid'))->toBe(0);

    $this->travel(3)->minutes();
    app()->call([new ReprocessPaymentWebhooks, 'handle']);

    assertCompletedOnce($user, $cashOut);
});

// --- unknown outcome --------------------------------------------------------------------

it('marks an unknown outcome and resends with the same key, never a new one', function () {
    [, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::unknown(), RecordingGateway::unknown(), RecordingGateway::accepted('rec_po_after_unknown'));

    runPayout($cashOut);
    $after = $cashOut->fresh();
    expect($after->status)->toBe(CashOutStatus::Processing)
        ->and($after->outcome_unknown)->toBeTrue()
        ->and($after->attempt)->toBe(0);

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    runPayout($cashOut);
    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    runPayout($cashOut);

    expect($this->gateway->keys())->toBe(array_fill(0, 3, "payout:{$cashOut->ulid}:0"))
        ->and($cashOut->fresh()->outcome_unknown)->toBeFalse()
        ->and($cashOut->fresh()->provider_ref)->toBe('rec_po_after_unknown');
});

it('treats an exception from the provider as an unknown outcome, not a failure', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(new RuntimeException('cURL error 28: Operation timed out'));

    try {
        runPayout($cashOut);
    } catch (Throwable) {
    }

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->outcome_unknown)->toBeTrue()
        ->and($cashOut->failure_reason)->toBeNull()
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
});

it('never refunds an unknown outcome automatically, however long it stays', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::unknown());
    runPayout($cashOut);

    $this->travel(30)->days();
    refundFailedPayouts();

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->fresh()->outcome_unknown)->toBeTrue()
        ->and(PF::groupsOfType($cashOut, ['cash_out_reversal']))->toBe([])
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
});

it('completes an unknown outcome when the provider later reports it paid', function () {
    [$user, $cashOut] = payoutCase();
    $this->gateway->willAnswer(RecordingGateway::unknown(), RecordingGateway::paid('rec_po_resend_paid'));
    runPayout($cashOut);

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    runPayout($cashOut);

    assertCompletedOnce($user, $cashOut);
    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:0"]);
});

it('uses a new key only after a definite failure', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $this->gateway->willAnswer(RecordingGateway::failed());
    runPayout($cashOut);
    $cashOut->fresh()->forceFill(['status' => CashOutStatus::Requested])->save();
    $this->gateway->willAnswer(RecordingGateway::accepted());

    runPayout($cashOut);

    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:1"]);
});

// --- the freeze under the wallet lock ---------------------------------------------------

it('holds a cash-out whose wallet was frozen after the request and never sends it', function () {
    [$user, $cashOut] = payoutCase();
    WF::freezeCashOut($user);

    runPayout($cashOut);

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->held_reason)->toBe('frozen')
        ->and($this->gateway->payouts)->toBe([])
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
    PF::assertLedgerClean();
});

it('reads the freeze under a FOR UPDATE lock on the wallet when claiming', function () {
    [$user, $cashOut] = payoutCase();
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks) {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'from `wallets`') && str_contains($sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    runPayout($cashOut);

    expect($locks)->not->toBeEmpty();
});

it('locks and returns the wallet in WalletService::lockForPayout, and refuses a frozen one', function () {
    [$user, $cashOut] = payoutCase();

    $wallet = DB::transaction(fn () => WF::service()->lockForPayout($cashOut));
    expect($wallet)->toBeInstanceOf(Wallet::class)
        ->and($wallet->user_id)->toBe($user->id);

    WF::freezeCashOut($user);
    expect(fn () => DB::transaction(fn () => WF::service()->lockForPayout($cashOut)))->toThrow(CashOutFrozen::class);
});

it('releases held cash-outs on unfreeze and pays them', function () {
    [$user, $cashOut] = payoutCase();
    $staff = AF::staff('admin');
    app(FraudService::class)->freezeCashOut($staff, $user, 'Checking a reported chargeback');
    runPayout($cashOut);
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held);

    Queue::fake([ProcessCashOut::class]);
    app(FraudService::class)->unfreezeCashOut($staff, $user->fresh(), 'Chargeback cleared');

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Requested)
        ->and($cashOut->fresh()->held_reason)->toBeNull();
    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => true);

    $this->gateway->willAnswer(RecordingGateway::paid());
    runPayout($cashOut);
    assertCompletedOnce($user, $cashOut);
});

it('leaves another user\'s held cash-out held on unfreeze', function () {
    [$user, $cashOut] = payoutCase();
    [$other, $otherCashOut] = payoutCase();
    $staff = AF::staff('admin');
    app(FraudService::class)->freezeCashOut($staff, $user, 'Checking a reported chargeback');
    app(FraudService::class)->freezeCashOut($staff, $other, 'Checking a reported chargeback');
    runPayout($cashOut);
    runPayout($otherCashOut);

    Queue::fake();
    app(FraudService::class)->unfreezeCashOut($staff, $user->fresh(), 'Chargeback cleared');

    expect($otherCashOut->fresh()->status)->toBe(CashOutStatus::Held);
});

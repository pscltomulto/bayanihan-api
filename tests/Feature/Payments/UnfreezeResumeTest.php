<?php

use App\Enums\CashOutStatus;
use App\Jobs\ProcessCashOut;
use App\Services\Admin\FraudService;
use App\Services\Admin\UserAdminService;
use App\Services\CashOutService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Fix round 1 (9a) E5: a resend refused by a freeze stays processing with an
| unknown outcome (it may have been paid, so it is never held). Unfreezing
| queues it again after commit, with the held cash-outs, and the resend uses
| the same key. Its row is locked before the wallet (0009 lock exception b).
*/

beforeEach(function () {
    PF::boot();
    $this->gateway = RecordingGateway::install();
    $this->staff = AF::staff('admin');
});

it('queues an unknown-outcome payout again on unfreeze and resends it with the same key', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $this->gateway->willAnswer(RecordingGateway::unknown());
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    app(FraudService::class)->freezeCashOut($this->staff, $user, 'Checking a reported chargeback');
    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    expect($this->gateway->payouts)->toHaveCount(1)
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($cashOut->fresh()->outcome_unknown)->toBeTrue();

    Queue::fake([ProcessCashOut::class]);
    app(FraudService::class)->unfreezeCashOut($this->staff, $user->fresh(), 'Chargeback cleared');

    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => $job->cashOut->is($cashOut) && $job->afterCommit === true);
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing);

    $this->gateway->willAnswer(RecordingGateway::paid());
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:0"])
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Paid);
    PF::assertLedgerClean();
});

it('does not queue a processing payout whose provider accepted it', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    app(FraudService::class)->freezeCashOut($this->staff, $user, 'Checking a reported chargeback');

    Queue::fake([ProcessCashOut::class]);
    app(FraudService::class)->unfreezeCashOut($this->staff, $user->fresh(), 'Chargeback cleared');

    Queue::assertNotPushed(ProcessCashOut::class);
});

it('locks the unknown-outcome cash-outs before the wallet on unfreeze', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subHour()]);
    app(FraudService::class)->freezeCashOut($this->staff, $user, 'Checking a reported chargeback');
    Queue::fake([ProcessCashOut::class]);
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update') && preg_match('/from `(cash_outs|wallets)`/', $query->sql, $m) === 1) {
            $locks[] = $m[1];
        }
    });

    app(FraudService::class)->unfreezeCashOut($this->staff, $user->fresh(), 'Chargeback cleared');

    expect($locks[0] ?? null)->toBe('cash_outs')
        ->and($locks)->toContain('wallets');
    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => $job->cashOut->is($cashOut));
});

it('releases only frozen holds, resumes unknown-outcome payouts and records both counts in the admin log', function () {
    [$user, $account] = PF::tierTwoWithAccount(5000);
    $frozenHolds = [
        PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_FROZEN]),
        PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_FROZEN]),
    ];
    $suspendedHold = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_SUSPENDED]);
    $resend = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subHour()]);
    app(FraudService::class)->freezeCashOut($this->staff, $user, 'Checking a reported chargeback');
    Queue::fake([ProcessCashOut::class]);

    app(FraudService::class)->unfreezeCashOut($this->staff, $user->fresh(), 'Chargeback cleared');

    foreach ($frozenHolds as $cashOut) {
        expect($cashOut->fresh()->status)->toBe(CashOutStatus::Requested)
            ->and($cashOut->fresh()->held_reason)->toBeNull();
    }
    expect($suspendedHold->fresh()->status)->toBe(CashOutStatus::Held)
        ->and($resend->fresh()->status)->toBe(CashOutStatus::Processing);
    Queue::assertPushed(ProcessCashOut::class, 3);
    $after = AF::logs('cash_out_unfreeze')->sole()->after;
    ksort($after);
    expect($after)->toBe(['cash_out_frozen' => false, 'cash_outs_released' => 2, 'cash_outs_resumed' => 1]);
});

it('records the number of released cash-outs in the reinstatement log', function () {
    [$user, $account] = PF::tierTwoWithAccount(5000);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_SUSPENDED]);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_FROZEN]);
    app(UserAdminService::class)->suspend($this->staff, $user, 'Reported for no-shows');
    Queue::fake([ProcessCashOut::class]);

    app(UserAdminService::class)->reinstate($this->staff, $user->fresh(), 'Cleared after a call');

    expect(AF::logs('user_reinstate')->sole()->after)->toBe(['status' => 'active', 'cash_outs_released' => 1]);
});

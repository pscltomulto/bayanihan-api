<?php

use App\Enums\CashOutStatus;
use App\Enums\UserStatus;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Models\User;
use App\Services\Admin\FraudService;
use App\Services\Admin\UserAdminService;
use App\Services\CashOutService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 1 (9a) E11: the payout claim locks the user row first (0009 lock
| order). A suspended or closed user's cash-out is held with held_reason
| suspended instead of sent (Q16: suspended is read-only), except a resend,
| which may already have been paid. Reinstating the user releases those
| holds and queues their payouts after commit.
*/

beforeEach(function () {
    PF::boot();
    $this->gateway = RecordingGateway::install();
});

/**
 * @return array{0: User, 1: CashOut}
 */
function suspendedPayoutCase(): array
{
    [$user, $account] = PF::tierTwoWithAccount(2000);

    return [$user, PF::requestedCashOut($user, $account, 1000)];
}

function runSuspendedPayout(CashOut $cashOut): void
{
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
}

it('holds a :dataset user\'s requested cash-out as suspended and sends nothing', function (UserStatus $status) {
    [$user, $cashOut] = suspendedPayoutCase();
    $user->forceFill(['status' => $status])->save();

    runSuspendedPayout($cashOut);

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->held_reason)->toBe(CashOutService::HELD_SUSPENDED)
        ->and($this->gateway->payouts)->toBe([])
        ->and(WF::wallet($user)->pending_cash_out)->toBe(1000);
    PF::assertLedgerClean();
})->with([UserStatus::Suspended, UserStatus::Closed]);

it('holds a deleted user\'s requested cash-out as suspended', function () {
    [$user, $cashOut] = suspendedPayoutCase();
    $user->delete();

    runSuspendedPayout($cashOut);

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
        ->and($this->gateway->payouts)->toBe([]);
});

it('still resends a suspended user\'s payout whose outcome is unknown, with the same key', function () {
    [$user, $cashOut] = suspendedPayoutCase();
    $this->gateway->willAnswer(RecordingGateway::unknown(), RecordingGateway::paid());
    runSuspendedPayout($cashOut);
    $user->forceFill(['status' => UserStatus::Suspended])->save();

    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    runSuspendedPayout($cashOut);

    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:0"])
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Paid);
});

it('locks the user row before the cash-out and the cash-out before the wallet when claiming', function () {
    [, $cashOut] = suspendedPayoutCase();
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update') && preg_match('/from `(users|cash_outs|wallets)`/', $query->sql, $m) === 1) {
            $locks[] = $m[1];
        }
    });

    app(CashOutService::class)->claim($cashOut);

    expect($locks)->toBe(['users', 'cash_outs', 'wallets']);
});

it('releases the suspended holds on reinstatement, queues them after commit and pays them', function () {
    [$user, $cashOut] = suspendedPayoutCase();
    $staff = AF::staff('admin');
    app(UserAdminService::class)->suspend($staff, $user, 'Reported for no-shows');
    runSuspendedPayout($cashOut);
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held);

    Queue::fake([ProcessCashOut::class]);
    app(UserAdminService::class)->reinstate($staff, $user->fresh(), 'Cleared after a call');

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Requested)
        ->and($cashOut->fresh()->held_reason)->toBeNull();
    Queue::assertPushed(ProcessCashOut::class, fn (ProcessCashOut $job) => $job->cashOut->is($cashOut) && $job->afterCommit === true);

    $this->gateway->willAnswer(RecordingGateway::paid());
    runSuspendedPayout($cashOut);
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Paid);
    PF::assertLedgerClean();
});

it('leaves a cash-out held by a freeze held on reinstatement', function () {
    [$user, $cashOut] = suspendedPayoutCase();
    $staff = AF::staff('admin');
    app(FraudService::class)->freezeCashOut($staff, $user, 'Checking a reported chargeback');
    runSuspendedPayout($cashOut);
    app(UserAdminService::class)->suspend($staff, $user->fresh(), 'Reported for no-shows');

    Queue::fake([ProcessCashOut::class]);
    app(UserAdminService::class)->reinstate($staff, $user->fresh(), 'Cleared after a call');

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Held)
        ->and($cashOut->fresh()->held_reason)->toBe(CashOutService::HELD_FROZEN);
    Queue::assertNotPushed(ProcessCashOut::class);
});

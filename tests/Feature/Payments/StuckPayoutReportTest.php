<?php

use App\Enums\CashOutStatus;
use App\Exceptions\PayoutStuck;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Services\CashOutService;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Fix round 3 (9a) H5: a result clears gave_up_at, so a payout that was paid
| or failed after the job gave up drops out of CashOut::stuckPayouts(); and a
| job whose provider cannot be used reports PayoutStuck only for a cash-out it
| left held as provider_unavailable or processing with an unknown outcome.
*/

beforeEach(function () {
    PF::boot();
    $this->gateway = RecordingGateway::install();
});

function givenUpPayout(): CashOut
{
    [$user, $account] = PF::tierTwoWithAccount(2000);

    return PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subHour(), 'gave_up_at' => now()]);
}

it('clears gave_up_at when a given-up payout is paid after all', function () {
    $cashOut = givenUpPayout();

    expect(app(CashOutService::class)->complete($cashOut, 'po_late_paid'))->toBeTrue();

    expect($cashOut->fresh()->gave_up_at)->toBeNull()
        ->and(CashOut::stuckPayouts()->whereKey($cashOut->id)->exists())->toBeFalse();
    PF::assertLedgerClean();
});

it('clears gave_up_at when a given-up payout fails definitely', function () {
    $cashOut = givenUpPayout();

    expect(app(CashOutService::class)->fail($cashOut, 'account_closed'))->toBeTrue();

    expect($cashOut->fresh()->gave_up_at)->toBeNull()
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Failed);
});

it('does not report a :dataset cash-out as stuck when a late job finds its provider unusable', function (CashOutStatus $status, array $attributes) {
    Exceptions::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn($status, $user, $account, 1000, ['provider' => 'paymongo'] + $attributes);

    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);

    Exceptions::assertNotReported(PayoutStuck::class);
    expect($cashOut->fresh()->status)->toBe($status);
})->with([
    'accepted processing' => [CashOutStatus::Processing, ['outcome_unknown' => false, 'provider_ref' => 'po_accepted', 'attempted_at' => now()->subMinutes(5)]],
    'frozen-held' => [CashOutStatus::Held, ['held_reason' => CashOutService::HELD_FROZEN]],
]);

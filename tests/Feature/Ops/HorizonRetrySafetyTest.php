<?php

use App\Jobs\ProcessCashOut;
use App\Jobs\ProcessPaymentWebhook;
use App\Jobs\RefundFailedPayouts;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Phase 10 plan task 5 (golden rules 2-4): Horizon can retry a money job
| after it already succeeded. A retry runs the stored job payload again, so
| each test runs the job, then a serialize/unserialize copy of it (what
| Horizon re-queues), and proves nothing changed: one ledger group, the same
| wallets and rows, ledger:check balanced.
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    $this->gateway = RecordingGateway::install();
});

function retried(object $job): void
{
    app()->call([unserialize(serialize($job)), 'handle']);
}

function ledgerBalanced(): void
{
    expect(Artisan::call('ledger:check'))->toBe(0, Artisan::output());
}

/**
 * @return array{0: User, 1: CashOut}
 */
function retryPayoutCase(): array
{
    [$user, $account] = PF::tierTwoWithAccount(2000);

    return [$user, PF::requestedCashOut($user, $account, 1000)];
}

it('changes nothing when Horizon retries ProcessCashOut after the payout was paid', function () {
    [, $cashOut] = retryPayoutCase();
    $this->gateway->willAnswer(RecordingGateway::accepted('rec_po_retry_1'));
    $job = new ProcessCashOut($cashOut->fresh());
    app()->call([$job, 'handle']);
    PF::payoutEvent($cashOut->fresh())[0]->assertOk();
    $before = PF::state();
    $sent = count($this->gateway->payouts);

    retried($job);

    expect(PF::state())->toBe($before)
        ->and($this->gateway->payouts)->toHaveCount($sent)
        ->and(PF::groupsOfType($cashOut->fresh(), ['cash_out_fee']))->toHaveCount(1);
    ledgerBalanced();
});

it('changes nothing when Horizon retries ProcessPaymentWebhook after the cash-in was credited', function () {
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);
    PF::checkoutEvent($cashIn)[0]->assertOk();
    $webhook = PaymentWebhook::query()->sole();
    $before = PF::state();

    retried(new ProcessPaymentWebhook($webhook));

    expect(PF::state())->toBe($before)
        ->and(PF::groups($cashIn->fresh()))->toHaveCount(1);
    ledgerBalanced();
});

it('changes nothing when Horizon retries RefundFailedPayouts after the refund', function () {
    [, $cashOut] = retryPayoutCase();
    $this->gateway->willAnswer(RecordingGateway::failed());
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    $this->travel(25)->hours();
    $job = new RefundFailedPayouts;
    app()->call([$job, 'handle']);
    $before = PF::state();

    retried($job);

    expect(PF::state())->toBe($before)
        ->and(PF::groupsOfType($cashOut->fresh(), ['cash_out_reversal']))->toHaveCount(1);
    ledgerBalanced();
});

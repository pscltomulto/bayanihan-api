<?php

use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 1 (9a) E7: a cash-out remembers the provider it was requested
| with (cash_outs.provider). Its payout and every resend go through that
| provider's gateway even after the configured driver changes, and a payout
| event is applied only to a cash-out of the provider that sent it.
*/

beforeEach(function () {
    PF::boot('wallet.cash-outs.store', 'webhooks.store');
    $this->gateway = RecordingGateway::install();
});

it('stores the configured provider on the cash-out at request time', function () {
    Queue::fake();
    [$user, $account] = PF::tierTwoWithAccount(2000);

    $ulid = PF::cashOut($user, 1000, $account)->assertCreated()->json('data.ulid');

    expect(CashOut::query()->where('ulid', $ulid)->sole()->provider)->toBe(PaymentProvider::Fake);
});

it('sends and resends through the cash-out\'s own provider after the configured driver changed', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    $this->gateway->willAnswer(RecordingGateway::unknown(), RecordingGateway::paid('rec_po_own_provider'));
    config(['bayanihan.payments.driver' => 'paymongo']);

    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);
    $this->travel(ProcessCashOut::TIMEOUT_SECONDS + 1)->seconds();
    app()->call([new ProcessCashOut($cashOut->fresh()), 'handle']);

    expect($this->gateway->keys())->toBe(["payout:{$cashOut->ulid}:0", "payout:{$cashOut->ulid}:0"])
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Paid);
});

it('does not apply a payout event to a cash-out of another provider', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['provider' => PaymentProvider::Paymongo, 'provider_ref' => 'po_other_provider']);
    $before = PF::state();

    PF::payoutEvent($cashOut)[0]->assertOk();

    $webhook = PaymentWebhook::query()->latest('id')->firstOrFail();
    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($webhook->error)->toBe('provider_mismatch')
        ->and($webhook->processed_at)->not->toBeNull()
        ->and(WF::state()['rows'])->toBe($before['rows']);
});

<?php

use App\Enums\CashOutStatus;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\CashOut;
use App\Models\PaymentWebhook;
use App\Services\CashOutService;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Fix round 1 (9a) E4: a payout event can arrive before the payout job stored
| the provider ref (unknown_ref). When the ref is stored (accepted, or paid
| with a ref), every payout event of that provider with that ref not yet
| applied is processed again, even one the sweeper gave up on after
| MAX_ATTEMPTS. Lookup through payment_webhooks (provider, event_ref).
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    RecordingGateway::install();
});

function earlyEventCase(): CashOut
{
    [$user, $account] = PF::tierTwoWithAccount(2000);

    return app(CashOutService::class)->claim(PF::requestedCashOut($user, $account, 1000));
}

function postEarlyPayoutEvent(CashOut $cashOut, string $ref): PaymentWebhook
{
    PF::payoutEvent($cashOut->replicate()->forceFill(['provider_ref' => $ref]))[0]->assertOk();

    return PaymentWebhook::query()->latest('id')->firstOrFail();
}

it('applies a payout event that came before the ref once the ref is stored 81 minutes later', function () {
    Exceptions::fake();
    $cashOut = earlyEventCase();
    $webhook = postEarlyPayoutEvent($cashOut, 'rec_po_early');
    expect($webhook->fresh()->error)->toBe('unknown_ref')
        ->and($webhook->fresh()->processed_at)->toBeNull();

    $webhook->forceFill(['attempts' => ReprocessPaymentWebhooks::MAX_ATTEMPTS - 1])->save();
    $this->travel(3)->minutes();
    app()->call([new ReprocessPaymentWebhooks, 'handle']);
    expect($webhook->fresh()->processed_at)->not->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), "payment webhook {$webhook->id}"));

    $this->travel(78)->minutes();
    app(CashOutService::class)->recordResult($cashOut, RecordingGateway::accepted('rec_po_early'));

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1)
        ->and($webhook->fresh()->error)->toBeNull()
        ->and($webhook->fresh()->processed_at)->not->toBeNull();
    PF::assertLedgerClean();
});

it('applies an early payout.failed once the ref is stored', function () {
    $cashOut = earlyEventCase();
    PF::event('payout.failed', ['ref' => 'rec_po_early_failed', 'failure_code' => 'account_closed'])[0]->assertOk();

    app(CashOutService::class)->recordResult($cashOut, RecordingGateway::accepted('rec_po_early_failed'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Failed)
        ->and($cashOut->fresh()->failure_reason)->toBe('account_closed');
});

it('closes an early event for a payout answered paid with the same ref, completing once', function () {
    $cashOut = earlyEventCase();
    $webhook = postEarlyPayoutEvent($cashOut, 'rec_po_early_paid');

    app(CashOutService::class)->recordResult($cashOut, RecordingGateway::paid('rec_po_early_paid'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1)
        ->and($webhook->fresh()->processed_at)->not->toBeNull()
        ->and($webhook->fresh()->error)->toBeNull();
});

it('leaves events about another ref or another provider alone', function () {
    $cashOut = earlyEventCase();
    $other = postEarlyPayoutEvent($cashOut, 'rec_po_someone_else');
    $otherProvider = postEarlyPayoutEvent($cashOut, 'rec_po_mine');
    $otherProvider->forceFill(['provider' => 'paymongo'])->save();

    app(CashOutService::class)->recordResult($cashOut, RecordingGateway::accepted('rec_po_mine'));

    expect($other->fresh()->error)->toBe('unknown_ref')
        ->and($otherProvider->fresh()->error)->toBe('unknown_ref')
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Processing);
});

it('keeps a reopened early event retryable when applying it throws, and pays once on the retry', function () {
    Exceptions::fake();
    $cashOut = earlyEventCase();
    $webhook = postEarlyPayoutEvent($cashOut, 'rec_po_early_throws');
    $webhook->forceFill(['attempts' => ReprocessPaymentWebhooks::MAX_ATTEMPTS, 'processed_at' => now()])->save();
    expect($webhook->fresh()->error)->toBe('unknown_ref');

    PF::failOnce(CashOut::class);
    app(CashOutService::class)->recordResult($cashOut, RecordingGateway::accepted('rec_po_early_throws'));

    expect($cashOut->fresh()->status)->toBe(CashOutStatus::Processing)
        ->and($webhook->fresh()->processed_at)->toBeNull()
        ->and($webhook->fresh()->attempts)->toBe(1)
        ->and($webhook->fresh()->error)->toContain('Forced failure');

    $this->travel(3)->minutes();
    app()->call([new ReprocessPaymentWebhooks, 'handle']);

    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBe(CashOutStatus::Paid)
        ->and(PF::groupsOfType($cashOut, ['cash_out_fee']))->toHaveCount(1)
        ->and($webhook->fresh()->processed_at)->not->toBeNull()
        ->and($webhook->fresh()->error)->toBeNull();
    PF::assertLedgerClean();
});

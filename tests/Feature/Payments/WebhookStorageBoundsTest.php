<?php

use App\Enums\CashInStatus;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\PaymentWebhook;
use App\Services\PaymentWebhookService;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;

/*
| Fix round 1 (9a) E6, code review MED + security M2: what a forger can make
| the webhook endpoint store is bounded. An event with an invalid signature
| is stored as a bounded record (the claimed id, the body's byte count and at
| most 2 KB of its start in base64) and closed at once (processed_at, error
| invalid_signature), after a tighter limiter of 20 invalid signatures a
| minute per IP (the 21st is answered 429 and not stored). A verified event
| that reaches MAX_ATTEMPTS is closed and reported, so the sweeper never
| scans it again.
*/

beforeEach(function () {
    PF::boot('webhooks.store');
    RecordingGateway::install();
});

function forgedWebhook(int $padding = 0, string $id = 'evt_fake_forged'): string
{
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_forged', 'amount_centavos' => 5125, 'note' => str_repeat('x', $padding)], id: $id);

    return $raw;
}

it('stores a forged event as a bounded record of at most 2 KB, closed at once', function () {
    $raw = forgedWebhook(60 * 1024);

    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);

    $webhook = PaymentWebhook::query()->sole();
    expect(array_keys($webhook->payload))->toEqualCanonicalizing(['claimed_id', 'bytes', 'truncated_base64'])
        ->and($webhook->payload['claimed_id'])->toBe('evt_fake_forged')
        ->and($webhook->payload['bytes'])->toBe(strlen($raw))
        ->and(strlen($webhook->payload['truncated_base64']))->toBeLessThanOrEqual(2048)
        ->and(base64_decode($webhook->payload['truncated_base64']))->toBe(substr($raw, 0, PaymentWebhookService::INVALID_BODY_BYTES))
        ->and(strlen((string) json_encode($webhook->payload)))->toBeLessThanOrEqual(2300)
        ->and($webhook->processed_at)->not->toBeNull()
        ->and($webhook->error)->toBe('invalid_signature')
        ->and($webhook->signature_valid)->toBeFalse();
});

it('answers the 21st invalid signature in a minute from one IP with 429 and stores nothing for it', function () {
    foreach (range(1, PaymentWebhookService::INVALID_PER_MINUTE) as $i) {
        $raw = forgedWebhook(id: "evt_fake_forged_{$i}");
        PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);
    }
    $raw = forgedWebhook(id: 'evt_fake_forged_over');

    assertErrorShape(PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger')), 429, 'TOO_MANY_REQUESTS');

    expect(PaymentWebhook::query()->count())->toBe(PaymentWebhookService::INVALID_PER_MINUTE);
});

it('keeps accepting verified events from an IP whose invalid signatures were limited', function () {
    foreach (range(1, PaymentWebhookService::INVALID_PER_MINUTE + 1) as $i) {
        $raw = forgedWebhook(id: "evt_fake_forged_{$i}");
        PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'));
    }
    $cashIn = PF::pendingCashIn(PF::tierOne());

    PF::checkoutEvent($cashIn)[0]->assertOk();

    expect($cashIn->fresh()->status)->toBe(CashInStatus::Paid);
});

it('allows invalid signatures again after a minute', function () {
    foreach (range(1, PaymentWebhookService::INVALID_PER_MINUTE) as $i) {
        $raw = forgedWebhook(id: "evt_fake_forged_{$i}");
        PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'));
    }

    $this->travel(61)->seconds();
    $raw = forgedWebhook(id: 'evt_fake_forged_later');

    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);
});

it('closes and reports a verified event when it reaches MAX_ATTEMPTS, so the sweeper never picks it again', function () {
    Exceptions::fake();
    $cashIn = PF::pendingCashIn(PF::tierOne());
    PF::failOnce(PaymentWebhook::class, 'updating');
    PF::checkoutEvent($cashIn)[0]->assertOk();
    $webhook = PaymentWebhook::query()->sole();
    $webhook->forceFill(['attempts' => ReprocessPaymentWebhooks::MAX_ATTEMPTS - 1])->save();
    PF::failOnce(PaymentWebhook::class, 'updating');

    $this->travel(3)->minutes();
    app()->call([new ReprocessPaymentWebhooks, 'handle']);

    $webhook = $webhook->fresh();
    expect($webhook->attempts)->toBe(ReprocessPaymentWebhooks::MAX_ATTEMPTS)
        ->and($webhook->processed_at)->not->toBeNull()
        ->and($webhook->error)->not->toBeNull()
        ->and($cashIn->fresh()->status)->toBe(CashInStatus::Pending);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), "payment webhook {$webhook->id}"));
});

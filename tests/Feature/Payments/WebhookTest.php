<?php

use App\Enums\PaymentProvider;
use App\Jobs\ProcessPaymentWebhook;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\PaymentWebhook;
use App\Services\PaymentWebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Support\PaymentFixtures as PF;

/*
| Plan task 7 (Q2, Q11, D6, golden rule 9): POST /api/v1/webhooks/{provider}.
|
| Contract assumed (plan "Request / response shapes"):
|   No auth, no CSRF, throttle payment-webhooks (300 per minute per IP), route api.v1.webhooks.store.
|   Every request with a parseable body is stored in payment_webhooks before anything else,
|   committed before processing:
|     verified → event_id = the provider's id, event_type = the parsed type, signature_valid true;
|     bad or missing signature → 401 INVALID_SIGNATURE, stored with signature_valid false under
|       event_id "invalid:{ulid}" (the claimed id stays inside payload), never processed (Q11);
|     unparseable body → 400 INVALID_PAYLOAD, stored under an "invalid:{ulid}" id, bounded
|       like an invalid signature and closed with error invalid_payload (fix round 2 G5).
|   200 {"received": true} for a new event, a duplicate (provider, event_id), an ignored type
|   and a processing error. 404 for an unknown or disabled provider (paymongo, xendit: no
|   driver yet; fake outside local/testing/staging). 413 over 64 KB, not stored.
|   ProcessPaymentWebhook is queued after commit; a duplicate of an unprocessed event is queued again.
*/

beforeEach(fn () => PF::boot('webhooks.store'));

function webhookCashIn(int $points = 500)
{
    return PF::pendingCashIn(PF::tierOne(), $points);
}

/**
 * MySQL's JSON column stores object keys in its own order, so both sides are key-sorted
 * before the strict comparison.
 *
 * @param  array<array-key, mixed>  $value
 * @return array<array-key, mixed>
 */
function webhookKeySorted(array $value): array
{
    ksort($value);

    return array_map(fn ($item) => is_array($item) ? webhookKeySorted($item) : $item, $value);
}

it('stores a signed event with its payload, processes it and answers 200 received', function () {
    $cashIn = webhookCashIn();
    [$raw, $signature, $id] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos, 'channel' => 'gcash']);

    $response = PF::postRaw($raw, $signature)->assertOk();

    expect($response->json())->toBe(['received' => true]);
    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->provider)->toBe(PaymentProvider::Fake)
        ->and($webhook->event_id)->toBe($id)
        ->and($webhook->event_type)->toBe('checkout.paid')
        ->and($webhook->signature_valid)->toBeTrue()
        ->and(webhookKeySorted($webhook->payload))->toBe(webhookKeySorted(json_decode($raw, true)))
        ->and($webhook->processed_at)->not->toBeNull()
        ->and($webhook->error)->toBeNull()
        ->and($webhook->event_ref)->toBe($cashIn->provider_ref)
        ->and($webhook->attempts)->toBe(0);
});

it('answers 200 to a duplicate event and stores nothing new', function () {
    $cashIn = webhookCashIn();
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos]);
    PF::postRaw($raw, $signature)->assertOk();
    $stored = PaymentWebhook::query()->sole()->toArray();

    PF::postRaw($raw, PF::sign($raw))->assertOk()->assertExactJson(['received' => true]);

    expect(PaymentWebhook::query()->count())->toBe(1)
        ->and(PaymentWebhook::query()->sole()->toArray())->toEqual($stored);
});

it('stores an event type it does not handle and answers 200', function () {
    [$raw, $signature] = PF::fakeWebhook('refund.created', ['ref' => 'fake_chk_x', 'amount_centavos' => 100]);
    $before = PF::state();

    PF::postRaw($raw, $signature)->assertOk();

    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->signature_valid)->toBeTrue()
        ->and($webhook->processed_at)->not->toBeNull()
        ->and(PF::state()['rows'])->toBe($before['rows']);
});

it('refuses a bad signature with 401 and keeps it for audit under its own invalid id (:dataset)', function (Closure $signature) {
    $cashIn = webhookCashIn();
    [$raw, , $claimed] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos]);

    assertErrorShape(PF::postRaw($raw, $signature($raw)), 401, 'INVALID_SIGNATURE');

    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->signature_valid)->toBeFalse()
        ->and($webhook->event_id)->toMatch('/^invalid:[0-9A-Za-z]{26}$/')
        ->and($webhook->event_id)->not->toBe($claimed)
        ->and(json_encode($webhook->payload))->toContain($claimed)
        ->and($cashIn->fresh()->status->value)->toBe('pending')
        ->and(PF::groups($cashIn))->toBe([]);
})->with([
    'wrong secret' => [fn (string $raw) => PF::sign($raw, secret: 'whsec_forger')],
    'stale timestamp' => [fn (string $raw) => PF::sign($raw, now()->getTimestamp() - 301)],
    'missing header' => [fn () => null],
    'garbage header' => [fn () => 'not-a-signature'],
]);

it('stores each forged event under its own id, so two forgeries with one claimed id are both kept', function () {
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x', 'amount_centavos' => 5125], id: 'evt_fake_claimed');

    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);
    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);

    expect(PaymentWebhook::query()->count())->toBe(2)
        ->and(PaymentWebhook::query()->pluck('event_id')->unique())->toHaveCount(2);
});

it('refuses an unparseable body with 400 INVALID_PAYLOAD and stores it bounded, closed and never processed', function () {
    $cashIn = webhookCashIn();
    $raw = '{"id":"evt_fake_broken","type":"checkout.paid","data":{"ref":"'.$cashIn->provider_ref.'"},"note":"'.str_repeat('x', 4000).'"';

    assertErrorShape(PF::postRaw($raw, PF::sign($raw)), 400, 'INVALID_PAYLOAD');

    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->event_id)->toStartWith('invalid:')
        ->and($webhook->signature_valid)->toBeTrue()
        ->and($webhook->processed_at)->not->toBeNull()
        ->and($webhook->error)->toBe('invalid_payload')
        ->and($webhook->payload)->toEqual([
            'claimed_id' => null,
            'bytes' => strlen($raw),
            'truncated_base64' => base64_encode(substr($raw, 0, PaymentWebhookService::INVALID_BODY_BYTES)),
        ]);

    $this->travel(ReprocessPaymentWebhooks::MIN_AGE_MINUTES + 1)->minutes();
    app()->call([new ReprocessPaymentWebhooks, 'handle']);
    app(PaymentWebhookService::class)->process($webhook);

    expect($webhook->fresh()->attempts)->toBe(0)
        ->and($webhook->fresh()->error)->toBe('invalid_payload')
        ->and($cashIn->fresh()->status->value)->toBe('pending')
        ->and(PF::groups($cashIn))->toBe([]);
});

it('refuses a body over 64 KB with 413 and stores nothing', function () {
    $cashIn = webhookCashIn();
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos, 'note' => str_repeat('x', 65 * 1024)]);

    PF::postRaw($raw, PF::sign($raw))->assertStatus(413);

    expect(PaymentWebhook::query()->count())->toBe(0)
        ->and($cashIn->fresh()->status->value)->toBe('pending');
});

it('accepts a body just under 64 KB', function () {
    [$raw] = PF::fakeWebhook('refund.created', ['ref' => 'fake_chk_x', 'amount_centavos' => 100, 'note' => str_repeat('x', 60 * 1024)]);

    PF::postRaw($raw, PF::sign($raw))->assertOk();
});

it('answers 404 for an unknown or disabled provider and stores nothing (:dataset)', function (string $provider) {
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x', 'amount_centavos' => 5125]);

    PF::postRaw($raw, $signature, $provider)->assertNotFound();

    expect(PaymentWebhook::query()->count())->toBe(0);
})->with(['stripe', 'paymongo', 'xendit', 'FAKE']);

it('answers 404 for the fake provider in production and stores nothing', function () {
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x', 'amount_centavos' => 5125]);
    $this->app['env'] = 'production';

    PF::postRaw($raw, $signature)->assertNotFound();

    expect(PaymentWebhook::query()->count())->toBe(0);
});

it('needs no token and no CSRF token', function () {
    $route = Route::getRoutes()->getByName('api.v1.webhooks.store');

    expect($route->methods())->toContain('POST')
        ->and($route->gatherMiddleware())->not->toContain('auth:sanctum')
        ->and($route->gatherMiddleware())->toContain('throttle:payment-webhooks');
});

it('limits webhooks to 300 a minute per IP', function () {
    $request = Request::create('/api/v1/webhooks/fake', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7']);
    $limits = (array) RateLimiter::limiter('payment-webhooks')($request);
    $limit = $limits[0] ?? $limits;

    expect($limit->maxAttempts)->toBe(300)
        ->and($limit->decaySeconds)->toBe(60)
        ->and((string) $limit->key)->toContain('203.0.113.7');
});

it('queues ProcessPaymentWebhook once for a new verified event and again for a duplicate still unprocessed', function () {
    Queue::fake();
    $cashIn = webhookCashIn();
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos]);

    PF::postRaw($raw, $signature)->assertOk();
    Queue::assertPushed(ProcessPaymentWebhook::class, 1);
    expect(PaymentWebhook::query()->sole()->processed_at)->toBeNull();

    PF::postRaw($raw, PF::sign($raw))->assertOk();
    Queue::assertPushed(ProcessPaymentWebhook::class, 2);
    expect(PaymentWebhook::query()->count())->toBe(1);
});

it('queues nothing for a forged event', function () {
    Queue::fake();
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x', 'amount_centavos' => 5125]);

    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);

    Queue::assertNotPushed(ProcessPaymentWebhook::class);
});

it('retries a webhook job 5 times with a backoff', function () {
    $job = new ProcessPaymentWebhook(PaymentWebhook::factory()->create(['provider' => PaymentProvider::Fake]));

    expect($job->tries)->toBe(5)
        ->and($job->backoff)->not->toBeEmpty();
});

it('credits a cash-in only from the webhook path: nothing in app/ but the payment services calls creditCashIn', function () {
    $callers = collect(File::allFiles(app_path()))
        ->filter(fn ($file) => str_contains((string) file_get_contents($file->getPathname()), 'creditCashIn('))
        ->map(fn ($file) => $file->getFilename())
        ->reject(fn (string $name) => $name === 'WalletService.php')
        ->values()->all();

    expect($callers)->not->toBeEmpty()
        ->and(array_diff($callers, ['PaymentWebhookService.php', 'CashInService.php']))->toBe([]);
});

it('has no app return or callback route that could credit a cash-in', function () {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->filter(fn (string $uri) => str_starts_with($uri, 'api/'));

    expect($uris->filter(fn (string $uri) => preg_match('/return|callback|redirect|success|complete/i', $uri) === 1)->values()->all())->toBe([]);
});

<?php

use App\Enums\PaymentProvider;
use App\Exceptions\Domain\InvalidPayload;
use App\Jobs\SendFakeWebhook;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Payments\PaymentGatewayManager;
use App\Payments\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Tests\Support\PaymentFixtures as PF;

/*
| Plan task 2: the PaymentGateway interface and FakeGateway.
|
| Contract assumed:
|   app(PaymentGatewayManager::class)->for(PaymentProvider::Fake) / ->default() return the gateway.
|   verifyWebhook(string $raw, array $headers): headers in the HeaderBag::all() shape
|     (lower-case name => list of values); "fake-signature" = "t={unix},v1={hex}",
|     v1 = HMAC-SHA256(secret, "{t}.{raw}"); t older than 300 s, or later than now, → false.
|   parseWebhook(string $raw): WebhookEvent with public readonly id, type
|     (checkout.paid|checkout.failed|checkout.expired|payout.paid|payout.failed|other), ref,
|     amountCentavos, occurredAt (CarbonImmutable from "created"), failureCode; anything that
|     is not a JSON object with id, type and data → InvalidPayload.
|   createCheckout(CashIn): Checkout with public readonly ref ("fake_chk_{cash-in ulid}"),
|     url (the signed fake-gateway.checkout.show URL), amountChargedCentavos, expiresAt.
|   sendPayout(CashOut, key): PayoutResult with public readonly status
|     (accepted|paid|failed|unknown), ref, failureCode — by the account number's last 4 digits.
|   SendFakeWebhook posts the signed event to route('api.v1.webhooks.store', 'fake') over Http.
|   Fake web routes: fake-gateway.checkout.show (GET, signed) and fake-gateway.checkout.submit
|     (POST to the same signed URL, outcome = pay|fail|cancel).
| Expected signatures and amounts are computed here (PaymentFixtures), never read
| back from FakeGateway.
*/

beforeEach(fn () => PF::boot());

function fakeGateway(): PaymentGateway
{
    return app(PaymentGatewayManager::class)->for(PaymentProvider::Fake);
}

/**
 * @return array<string, list<string>>
 */
function fakeHeaders(string $signature): array
{
    return ['fake-signature' => [$signature], 'content-type' => ['application/json']];
}

function fakeCashOutTo(string $number, int $points = 1000): CashOut
{
    [$user, $account] = PF::tierTwoWithAccount(2000, $number);

    return PF::requestedCashOut($user, $account, $points);
}

/**
 * Run the SendFakeWebhook jobs queued so far with Http faked; return the requests they sent.
 *
 * @return list<HttpRequest>
 */
function fakeWebhooksSent(): array
{
    Http::fake(['*' => Http::response(['received' => true])]);
    $sent = [];

    foreach (Queue::pushed(SendFakeWebhook::class) as $job) {
        app()->call([$job, 'handle']);
    }

    Http::assertSent(function (HttpRequest $request) use (&$sent) {
        $sent[] = $request;

        return true;
    });

    return $sent;
}

// --- signatures ---------------------------------------------------------------------------

it('verifies a body signed with the webhook secret', function () {
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x', 'amount_centavos' => 5125]);

    expect(fakeGateway()->verifyWebhook($raw, fakeHeaders($signature)))->toBeTrue();
});

it('accepts a signature exactly 300 seconds old', function () {
    $this->freezeSecond();
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x'], at: now()->getTimestamp() - 300);

    expect(fakeGateway()->verifyWebhook($raw, fakeHeaders($signature)))->toBeTrue();
});

it('refuses a bad signature (:dataset)', function (Closure $tamper) {
    $this->freezeSecond();
    [$raw, $headers] = $tamper();

    expect(fakeGateway()->verifyWebhook($raw, $headers))->toBeFalse();
})->with([
    'tampered body' => [function () {
        [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x', 'amount_centavos' => 5125]);

        return [str_replace('5125', '5126', $raw), fakeHeaders($signature)];
    }],
    'wrong secret' => [function () {
        [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x'], secret: 'whsec_someone_else');

        return [$raw, fakeHeaders($signature)];
    }],
    'missing header' => [function () {
        [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x']);

        return [$raw, ['content-type' => ['application/json']]];
    }],
    'malformed header' => [function () {
        [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x']);

        return [$raw, fakeHeaders('v1=deadbeef')];
    }],
    't 301 seconds old' => [function () {
        [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x'], at: now()->getTimestamp() - 301);

        return [$raw, fakeHeaders($signature)];
    }],
    't in the future' => [function () {
        [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x'], at: now()->getTimestamp() + 60);

        return [$raw, fakeHeaders($signature)];
    }],
    'one byte off' => [function () {
        [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x']);
        $last = substr($signature, -1);

        return [$raw, fakeHeaders(substr($signature, 0, -1).($last === '0' ? '1' : '0'))];
    }],
    'signature of another timestamp' => [function () {
        [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x'], at: now()->getTimestamp() - 10);

        return [$raw, fakeHeaders(preg_replace('/^t=\d+/', 't='.now()->getTimestamp(), $signature))];
    }],
]);

it('refuses every webhook while the fake webhook secret is empty', function () {
    config(['bayanihan.payments.fake.webhook_secret' => '']);
    [$raw, $signature] = PF::fakeWebhook('checkout.paid', ['ref' => 'fake_chk_x'], secret: '');

    expect(fn () => fakeGateway()->verifyWebhook($raw, fakeHeaders($signature)))->toThrow(LogicException::class);
});

// --- parsing ------------------------------------------------------------------------------

it('parses a :dataset event into the provider-neutral shape', function (string $type, array $data, ?string $failure) {
    [$raw, , $id] = PF::fakeWebhook($type, $data, created: 1762916400);

    $event = fakeGateway()->parseWebhook($raw);

    expect($event)->toBeInstanceOf(WebhookEvent::class)
        ->and($event->id)->toBe($id)
        ->and($event->type)->toBe($type)
        ->and($event->ref)->toBe($data['ref'])
        ->and($event->amountCentavos)->toBe($data['amount_centavos'])
        ->and($event->occurredAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($event->occurredAt->getTimestamp())->toBe(1762916400)
        ->and($event->failureCode)->toBe($failure);
})->with([
    'checkout.paid' => ['checkout.paid', ['ref' => 'fake_chk_01JCB2', 'amount_centavos' => 51250, 'channel' => 'gcash'], null],
    'checkout.failed' => ['checkout.failed', ['ref' => 'fake_chk_01JCB2', 'amount_centavos' => 51250, 'failure_code' => 'declined'], 'declined'],
    'checkout.expired' => ['checkout.expired', ['ref' => 'fake_chk_01JCB2', 'amount_centavos' => 51250], null],
    'payout.paid' => ['payout.paid', ['ref' => 'fake_po_01JCD1', 'amount_centavos' => 98500], null],
    'payout.failed' => ['payout.failed', ['ref' => 'fake_po_01JCD1', 'amount_centavos' => 98500, 'failure_code' => 'account_invalid'], 'account_invalid'],
]);

it('parses an event type it does not know as other', function () {
    [$raw] = PF::fakeWebhook('refund.created', ['ref' => 'fake_chk_x', 'amount_centavos' => 100]);

    expect(fakeGateway()->parseWebhook($raw)->type)->toBe('other');
});

it('refuses a body that is not an event (:dataset)', function (string $raw) {
    expect(fn () => fakeGateway()->parseWebhook($raw))->toThrow(InvalidPayload::class);
})->with([
    'garbage' => ['not json at all'],
    'truncated JSON' => ['{"id":"evt_fake_1","type":"checkout.paid"'],
    'a JSON list' => ['[1,2,3]'],
    'no id' => ['{"type":"checkout.paid","created":1762916400,"data":{"ref":"fake_chk_x","amount_centavos":5125}}'],
    'no type' => ['{"id":"evt_fake_1","created":1762916400,"data":{"ref":"fake_chk_x","amount_centavos":5125}}'],
    'no data' => ['{"id":"evt_fake_1","type":"checkout.paid","created":1762916400}'],
]);

// --- checkout -----------------------------------------------------------------------------

it('charges :dataset with the fake provider fee rounded up', function (int $points, int $centavos) {
    $cashIn = PF::pendingCashIn(PF::tierOne(), $points, ['provider_ref' => null]);

    $checkout = fakeGateway()->createCheckout($cashIn);

    expect($checkout->amountChargedCentavos)->toBe($centavos)
        ->and($centavos)->toBe(PF::charged($points));
})->with([
    '₱50 → 5,125 centavos' => [50, 5125],
    '₱500 → 51,250 centavos' => [500, 51250],
    '₱51 → 5,228 centavos (127.5 rounded up)' => [51, 5228],
    '₱10,000 → 1,025,000 centavos' => [10000, 1025000],
]);

it('names the checkout fake_chk_{cash-in ulid} and points it at the signed fake checkout page, expiring within 60 minutes', function () {
    $this->freezeSecond();
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500, ['provider_ref' => null]);

    $checkout = fakeGateway()->createCheckout($cashIn);

    expect($checkout->ref)->toBe('fake_chk_'.$cashIn->ulid)
        ->and($checkout->url)->toContain('/fake-gateway/checkout/fake_chk_'.$cashIn->ulid)
        ->and($checkout->url)->toContain('signature=')
        ->and($checkout->expiresAt->greaterThan(now()))->toBeTrue()
        ->and($checkout->expiresAt->lessThanOrEqualTo(now()->addMinutes(60)))->toBeTrue();
});

// --- payouts ------------------------------------------------------------------------------

it('fails a payout to an account ending 0000 at once with account_invalid and sends no event', function () {
    Queue::fake();
    $cashOut = fakeCashOutTo('09170000000');

    $result = fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0");

    expect($result->status)->toBe('failed')
        ->and($result->failureCode)->toBe('account_invalid');
    Queue::assertNotPushed(SendFakeWebhook::class);
});

it('answers unknown (a timeout) for an account ending 1111 and sends no event', function () {
    Queue::fake();
    $cashOut = fakeCashOutTo('09171111111');

    expect(fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0")->status)->toBe('unknown');
    Queue::assertNotPushed(SendFakeWebhook::class);
});

it('accepts a payout to an account ending :dataset and later sends a signed :dataset event for its ref', function (string $number, string $type) {
    Queue::fake();
    $cashOut = fakeCashOutTo($number);

    $result = fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0");

    expect($result->status)->toBe('accepted')
        ->and($result->ref)->toBeString()->not->toBe('');
    Queue::assertPushed(SendFakeWebhook::class, 1);

    $sent = fakeWebhooksSent();
    expect($sent)->toHaveCount(1);
    $body = json_decode($sent[0]->body(), true);
    expect($body['type'])->toBe($type)
        ->and($body['data']['ref'])->toBe($result->ref)
        ->and($body['data']['amount_centavos'])->toBe($cashOut->net_amount * 100);
})->with([
    '2222 (payout.failed)' => ['09172222222', 'payout.failed'],
    '4567 (payout.paid)' => ['09171234567', 'payout.paid'],
]);

it('honours the idempotency key: the same key twice is one payout with the same ref', function () {
    Queue::fake();
    $cashOut = fakeCashOutTo('09171234567');

    $first = fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0");
    $second = app(PaymentGatewayManager::class)->for(PaymentProvider::Fake)->sendPayout($cashOut->fresh(), "payout:{$cashOut->ulid}:0");

    expect($second->ref)->toBe($first->ref)
        ->and($second->status)->toBe($first->status);
    Queue::assertPushed(SendFakeWebhook::class, 1);
});

it('sends the payout event on a resend with the same key when queueing it failed the first time', function () {
    $queue = new class(app()) extends QueueFake
    {
        public int $failures = 1;

        public function later($delay, $job, $data = '', $queue = null)
        {
            if ($this->failures-- > 0) {
                throw new RuntimeException('Queue down');
            }

            return parent::later($delay, $job, $data, $queue);
        }
    };
    Queue::swap($queue);
    $cashOut = fakeCashOutTo('09171234567');

    expect(fn () => fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0"))->toThrow(RuntimeException::class, 'Queue down');
    $result = fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0");

    expect($result->status)->toBe('accepted');
    Queue::assertPushed(SendFakeWebhook::class, 1);
    $body = json_decode(fakeWebhooksSent()[0]->body(), true);
    expect($body['data']['ref'])->toBe($result->ref);
});

it('treats a new key as a new payout with a new ref', function () {
    Queue::fake();
    $cashOut = fakeCashOutTo('09171234567');

    $first = fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:0");
    $second = fakeGateway()->sendPayout($cashOut, "payout:{$cashOut->ulid}:1");

    expect($second->ref)->not->toBe($first->ref);
    Queue::assertPushed(SendFakeWebhook::class, 2);
});

// --- the fake checkout page ---------------------------------------------------------------

function fakeCheckoutCashIn(int $points = 500): CashIn
{
    $cashIn = PF::pendingCashIn(PF::tierOne(), $points, ['provider_ref' => null]);
    $checkout = fakeGateway()->createCheckout($cashIn);
    $cashIn->forceFill(['provider_ref' => $checkout->ref, 'checkout_url' => $checkout->url, 'amount_charged_centavos' => $checkout->amountChargedCentavos])->save();

    return $cashIn->fresh();
}

it('shows the checkout page on its signed URL with the amount and a FAKE banner', function () {
    $cashIn = fakeCheckoutCashIn(500);

    $response = $this->get($cashIn->checkout_url)->assertOk();

    expect((string) $response->getContent())->toContain('FAKE')
        ->toContain('512.50')
        ->toContain('Pay')
        ->toContain('Fail')
        ->toContain('Cancel');
});

it('refuses the checkout page without a valid signature (:dataset)', function (Closure $url) {
    $cashIn = fakeCheckoutCashIn();

    $this->get($url($cashIn))->assertForbidden();
})->with([
    'tampered signature' => [fn (CashIn $c) => preg_replace('/signature=[0-9a-f]/', 'signature=z', (string) $c->checkout_url)],
    'unsigned' => [fn (CashIn $c) => strtok((string) $c->checkout_url, '?')],
    'another ref on the same signature' => [fn (CashIn $c) => str_replace((string) $c->provider_ref, 'fake_chk_01JCB2H6N8Q0S2U4W6Y8A0C2E4', (string) $c->checkout_url)],
]);

it('answers 404 on the checkout page and its Pay post wherever the fake provider is not usable, even with a valid signature', function () {
    Queue::fake();
    $cashIn = fakeCheckoutCashIn();
    app()->detectEnvironment(fn () => 'production');

    $this->get($cashIn->checkout_url)->assertNotFound();
    // Outside the testing environment the request forgery check runs first; past it the guard still answers 404.
    $this->withoutMiddleware(PreventRequestForgery::class)->post($cashIn->checkout_url, ['outcome' => 'pay'])->assertNotFound();

    Queue::assertNotPushed(SendFakeWebhook::class);
});

it('throttles the fake checkout routes to 30 requests a minute per IP', function () {
    $cashIn = fakeCheckoutCashIn();

    foreach (range(1, 30) as $i) {
        $this->get($cashIn->checkout_url)->assertOk();
    }

    $this->get($cashIn->checkout_url)->assertStatus(429);
});

it('refuses the checkout page once its signed URL has expired', function () {
    $cashIn = fakeCheckoutCashIn();

    $this->travel(61)->minutes();

    $this->get($cashIn->checkout_url)->assertForbidden();
});

it('queues one signed checkout.paid event when the payer taps Pay', function () {
    Queue::fake();
    $cashIn = fakeCheckoutCashIn(500);

    $response = $this->post($cashIn->checkout_url, ['outcome' => 'pay']);

    expect($response->status())->toBeLessThan(400);
    Queue::assertPushed(SendFakeWebhook::class, 1);
    expect($cashIn->fresh()->status->value)->toBe('pending');
});

it('posts the Pay event to the webhook route with a valid signature, the ref and the amount charged', function () {
    $this->freezeSecond();
    Queue::fake();
    $cashIn = fakeCheckoutCashIn(500);
    $this->post($cashIn->checkout_url, ['outcome' => 'pay']);

    $sent = fakeWebhooksSent();

    expect($sent)->toHaveCount(1);
    $request = $sent[0];
    $body = json_decode($request->body(), true);
    preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', (string) $request->header('Fake-Signature')[0], $m);
    expect($request->url())->toBe(route('api.v1.webhooks.store', 'fake'))
        ->and($request->method())->toBe('POST')
        ->and($m)->toHaveCount(3)
        ->and($m[2])->toBe(hash_hmac('sha256', $m[1].'.'.$request->body(), PF::SECRET))
        ->and($body['type'])->toBe('checkout.paid')
        ->and($body['id'])->toStartWith('evt_fake_')
        ->and($body['data']['ref'])->toBe($cashIn->provider_ref)
        ->and($body['data']['amount_centavos'])->toBe(51250);
});

it('queues a checkout.failed event when the payer taps Fail', function () {
    Queue::fake();
    $cashIn = fakeCheckoutCashIn();
    $this->post($cashIn->checkout_url, ['outcome' => 'fail']);

    $sent = fakeWebhooksSent();

    expect($sent)->toHaveCount(1)
        ->and(json_decode($sent[0]->body(), true)['type'])->toBe('checkout.failed');
});

it('refuses an unknown outcome and queues nothing', function () {
    Queue::fake();
    $cashIn = fakeCheckoutCashIn();

    $this->post($cashIn->checkout_url, ['outcome' => 'refund'])->assertSessionHasErrors('outcome');

    Queue::assertNotPushed(SendFakeWebhook::class);
});

it('refuses a Pay post without the signature', function () {
    Queue::fake();
    $cashIn = fakeCheckoutCashIn();

    $this->post(strtok((string) $cashIn->checkout_url, '?'), ['outcome' => 'pay'])->assertForbidden();

    Queue::assertNotPushed(SendFakeWebhook::class);
});

it('never credits from the checkout page itself: the cash-in stays pending and no ledger row exists until the webhook', function () {
    Queue::fake();
    $cashIn = fakeCheckoutCashIn();

    $this->post($cashIn->checkout_url, ['outcome' => 'pay']);

    expect($cashIn->fresh()->status->value)->toBe('pending')
        ->and(PF::groups($cashIn))->toBe([]);
});

it('resolves the fake driver as the default gateway outside production', function () {
    expect(app(PaymentGatewayManager::class)->default())->toBeInstanceOf(FakeGateway::class)
        ->and(app(FakeGateway::class))->toBeInstanceOf(PaymentGateway::class);
});

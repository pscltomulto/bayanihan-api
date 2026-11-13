<?php

use App\Enums\CashInStatus;
use App\Jobs\ExpireCashIns;
use App\Models\CashIn;
use App\Models\LedgerEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 6 (Q3, Q4, Q5): POST /api/v1/wallet/cash-ins and GET /api/v1/wallet/cash-ins/{ulid}.
|
| Contract assumed (plan "Request / response shapes"):
|   POST {points, channel} + Idempotency-Key (8–64 [A-Za-z0-9_-]) → 201
|     {data: {ulid, points, channel, provider, amount_charged_centavos, status, checkout_url,
|             expires_at, paid_at, created_at, …}} — never provider_ref or request_key.
|   Same key + same body → 200 with the stored record and no second checkout; same key with
|   another body → 409 IDEMPOTENCY_CONFLICT. Errors: 422 VALIDATION_FAILED (points below
|   fees.cash_in_min or above limits.cash_in_max, channel), 403 TIER_TOO_LOW (tier 0),
|   403 ACCOUNT_SUSPENDED, 409 LIMIT_REACHED {limit: cash_in_daily_max|max_pending_cash_ins, max},
|   503 PAYMENTS_NOT_LIVE (no row), 502 PAYMENT_PROVIDER_UNAVAILABLE (row kept failed with
|   failure_reason provider_unavailable; the same key replays that failed record with 200).
|   Daily cap: today's (Manila) paid + pending points + this ≤ limits.cash_in_daily_max.
|   Route names api.v1.wallet.cash-ins.store / .show; throttle cash-ins 10 per hour per user.
| A cash-in never writes a ledger row before its webhook (golden rule 9).
*/

beforeEach(function () {
    PF::boot('wallet.cash-ins.store', 'wallet.cash-ins.show');
    $this->gateway = RecordingGateway::install();
});

const CASH_IN_KEYS = ['ulid', 'points', 'channel', 'provider', 'amount_charged_centavos', 'status', 'checkout_url', 'expires_at', 'paid_at', 'created_at'];

it('opens a pending fake checkout and moves no money', function () {
    $this->freezeSecond();
    $user = PF::tierOne(300);
    $before = WF::state();

    $response = PF::cashIn($user, 500, 'gcash', 'buy-500-key-01')->assertCreated();

    $data = $response->json('data');
    expect(array_keys($data))->toContain(...CASH_IN_KEYS)
        ->and($data)->toMatchArray(['points' => 500, 'channel' => 'gcash', 'provider' => 'fake', 'amount_charged_centavos' => 51250, 'status' => 'pending', 'paid_at' => null])
        ->and($data['checkout_url'])->toContain('/fake-gateway/checkout/fake_chk_'.$data['ulid'])->toContain('signature=')
        ->and($data['created_at'])->toBe(now()->utc()->toIso8601ZuluString());

    $cashIn = CashIn::query()->where('ulid', $data['ulid'])->sole();
    expect($cashIn->user_id)->toBe($user->id)
        ->and($cashIn->status)->toBe(CashInStatus::Pending)
        ->and($cashIn->request_key)->toBe('buy-500-key-01')
        ->and($cashIn->provider_ref)->toBe('fake_chk_'.$cashIn->ulid)
        ->and($cashIn->amount_charged_centavos)->toBe(PF::charged(500))
        ->and(PF::groups($cashIn))->toBe([])
        ->and(WF::state())->toBe($before);
});

it('expires the checkout within timers.cash_in_expiry_minutes', function () {
    $this->freezeSecond();
    W::setSetting('timers', 'cash_in_expiry_minutes', 30);

    $expires = PF::cashIn(PF::tierOne(), 500)->assertCreated()->json('data.expires_at');

    expect(strtotime($expires))->toBeGreaterThan(now()->getTimestamp())
        ->and(strtotime($expires))->toBeLessThanOrEqual(now()->addMinutes(30)->getTimestamp());
});

it('calls the provider outside any database transaction', function () {
    $baseline = DB::transactionLevel();

    PF::cashIn(PF::tierOne(), 500)->assertCreated();

    expect($this->gateway->checkoutTransactionLevels)->toBe([$baseline]);
});

it('never returns the provider ref or the request key', function () {
    $user = PF::tierOne();
    $response = PF::cashIn($user, 500, 'gcash', 'secret-key-0001')->assertCreated();
    $cashIn = CashIn::query()->sole();

    expect($response->json('data'))->not->toHaveKeys(['provider_ref', 'request_key', 'id', 'user_id'])
        ->and(json_encode($response->json('data')))->not->toContain('secret-key-0001');
    PF::assertPrivate(PF::showCashIn($user, $cashIn));
});

it('replays the same key and body with 200, the same record and no second checkout', function () {
    $user = PF::tierOne();
    $first = PF::cashIn($user, 500, 'gcash', 'retry-cash-in-1')->assertCreated();

    $second = PF::cashIn($user, 500, 'gcash', 'retry-cash-in-1')->assertOk();

    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and($second->json('data.checkout_url'))->toBe($first->json('data.checkout_url'))
        ->and(CashIn::query()->count())->toBe(1)
        ->and($this->gateway->checkoutCalls)->toBe(1);
});

it('refuses the same key with another body as 409 IDEMPOTENCY_CONFLICT (:dataset)', function (array $body) {
    $user = PF::tierOne();
    PF::cashIn($user, 500, 'gcash', 'retry-cash-in-2')->assertCreated();

    assertErrorShape(PF::cashIn($user, $body['points'], $body['channel'], 'retry-cash-in-2'), 409, 'IDEMPOTENCY_CONFLICT');

    expect(CashIn::query()->count())->toBe(1)
        ->and($this->gateway->checkoutCalls)->toBe(1);
})->with([
    'other points' => [['points' => 501, 'channel' => 'gcash']],
    'other channel' => [['points' => 500, 'channel' => 'maya']],
]);

it('keeps request keys separate between users', function () {
    PF::cashIn(PF::tierOne(), 500, 'gcash', 'shared-cash-in')->assertCreated();
    PF::cashIn(PF::tierOne(), 500, 'gcash', 'shared-cash-in')->assertCreated();

    expect(CashIn::query()->count())->toBe(2);
});

it('requires a well-formed Idempotency-Key header (:dataset)', function (?string $key) {
    app('auth')->forgetGuards();
    $headers = $key === null ? [] : ['Idempotency-Key' => $key];

    $response = $this->withToken(AuthFixtures::token(PF::tierOne()))->postJson('/api/v1/wallet/cash-ins', ['points' => 500, 'channel' => 'gcash'], $headers);

    assertErrorShape($response, 422, 'VALIDATION_FAILED');
    expect(CashIn::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'too short' => ['abc1234'],
    'bad characters' => ['bad key with spaces!'],
    'too long' => [str_repeat('a', 65)],
]);

it('refuses an invalid body with 422 on the field (:dataset)', function (mixed $points, mixed $channel, string $field) {
    AuthFixtures::assertValidationError(PF::api(PF::tierOne(), 'POST', '/api/v1/wallet/cash-ins', ['points' => $points, 'channel' => $channel], ['Idempotency-Key' => PF::key()]), $field);

    expect(CashIn::query()->count())->toBe(0);
})->with([
    'below fees.cash_in_min' => [49, 'gcash', 'points'],
    'above limits.cash_in_max' => [10001, 'gcash', 'points'],
    'zero' => [0, 'gcash', 'points'],
    'negative' => [-500, 'gcash', 'points'],
    'a fraction' => [500.5, 'gcash', 'points'],
    'missing points' => [null, 'gcash', 'points'],
    'unknown channel' => [500, 'paypal', 'channel'],
    'missing channel' => [500, null, 'channel'],
]);

it('accepts the minimum and the maximum', function () {
    $user = PF::tierOne();

    PF::cashIn($user, 50)->assertCreated()->assertJsonPath('data.amount_charged_centavos', 5125);
    PF::cashIn($user, 10000)->assertCreated();
});

it('reads the minimum and maximum from the settings', function () {
    W::setSetting('fees', 'cash_in_min', 100);
    W::setSetting('limits', 'cash_in_max', 2000);
    $user = PF::tierOne();

    AuthFixtures::assertValidationError(PF::cashIn($user, 99), 'points');
    AuthFixtures::assertValidationError(PF::cashIn($user, 2001), 'points');
    PF::cashIn($user, 2000)->assertCreated();
});

it('refuses tier 0 with 403 TIER_TOO_LOW and lets tier 1 and tier 2 cash in (Q5)', function () {
    assertErrorShape(PF::cashIn(T::poster(0, 0)), 403, 'TIER_TOO_LOW');
    expect(CashIn::query()->count())->toBe(0);

    PF::cashIn(PF::tierOne())->assertCreated();
    PF::cashIn(PF::tierTwo())->assertCreated();
});

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED', function () {
    $user = PF::tierOne();
    R::suspend($user);

    assertErrorShape(PF::cashIn($user), 403, 'ACCOUNT_SUSPENDED');
    expect(CashIn::query()->count())->toBe(0);
});

it('answers 503 PAYMENTS_NOT_LIVE while payments are not live, writing nothing and calling no provider (Q3)', function () {
    PF::live(false);
    $user = PF::tierOne();
    $before = PF::state();

    assertErrorShape(PF::cashIn($user, 500, 'gcash', 'not-live-key-1'), 503, 'PAYMENTS_NOT_LIVE');

    expect(PF::state())->toBe($before)
        ->and($this->gateway->checkoutCalls)->toBe(0);
});

it('refuses a fourth unpaid checkout with 409 LIMIT_REACHED max_pending_cash_ins', function () {
    $user = PF::tierOne();
    foreach (range(1, 3) as $i) {
        PF::cashIn($user, 100)->assertCreated();
    }

    $response = PF::cashIn($user, 100);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toMatchArray(['limit' => 'max_pending_cash_ins', 'max' => 3])
        ->and(CashIn::query()->count())->toBe(3)
        ->and($this->gateway->checkoutCalls)->toBe(3);
});

it('does not count paid cash-ins, or failed or expired ones past their expiry grace, as unpaid checkouts', function () {
    $user = PF::tierOne();
    WF::fund($user, 100);
    PF::pendingCashIn($user, 100, ['status' => CashInStatus::Failed, 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES + 1)]);
    PF::pendingCashIn($user, 100, ['status' => CashInStatus::Expired, 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES + 1)]);
    PF::pendingCashIn($user, 100);
    PF::pendingCashIn($user, 100);

    PF::cashIn($user, 100)->assertCreated();
});

it('refuses a cash-in that would pass the daily maximum with 409 LIMIT_REACHED cash_in_daily_max', function () {
    $user = PF::tierOne();
    WF::fund($user, 15000);
    PF::pendingCashIn($user, 4000);

    $response = PF::cashIn($user, 1001);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toMatchArray(['limit' => 'cash_in_daily_max', 'max' => 20000])
        ->and($this->gateway->checkoutCalls)->toBe(0);
});

it('accepts a cash-in that reaches the daily maximum exactly', function () {
    $user = PF::tierOne();
    WF::fund($user, 15000);
    PF::pendingCashIn($user, 4000);

    PF::cashIn($user, 1000)->assertCreated();
});

it('does not count failed or expired cash-ins past their expiry grace towards the daily maximum', function () {
    $user = PF::tierOne();
    PF::pendingCashIn($user, 10000, ['status' => CashInStatus::Failed, 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES + 1)]);
    PF::pendingCashIn($user, 10000, ['status' => CashInStatus::Expired, 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES + 1)]);
    PF::pendingCashIn($user, 10000);

    PF::cashIn($user, 10000)->assertCreated();
});

it('resets the daily maximum at midnight Manila (16:00 UTC)', function () {
    $this->travelTo(Carbon::parse('2026-11-12 15:59:59', 'UTC'));
    $user = PF::tierOne();
    $old = WF::fund($user, 10000);
    $old->forceFill(['created_at' => now(), 'paid_at' => now()])->save();
    PF::pendingCashIn($user, 10000, ['created_at' => now()]);
    assertErrorShape(PF::cashIn($user, 100), 409, 'LIMIT_REACHED');

    $this->travelTo(Carbon::parse('2026-11-12 16:00:00', 'UTC'));

    PF::cashIn($user, 10000)->assertCreated();
});

it('reads the caps from limits.cash_in_daily_max and limits.max_pending_cash_ins', function () {
    W::setSetting('limits', 'max_pending_cash_ins', 1);
    W::setSetting('limits', 'cash_in_daily_max', 600);
    W::setSetting('limits', 'cash_in_max', 600);
    $user = PF::tierOne();
    PF::cashIn($user, 100)->assertCreated();

    expect(PF::cashIn($user, 100)->json('errors.limit'))->toBe('max_pending_cash_ins');

    $other = PF::tierOne();
    expect(PF::cashIn($other, 601)->status())->toBe(422);
    PF::cashIn($other, 600)->assertCreated();
});

it('keeps the cash-in as failed and answers 502 when the provider cannot open a checkout', function () {
    $this->gateway->checkoutDown = true;
    $user = PF::tierOne();
    $before = WF::state();

    assertErrorShape(PF::cashIn($user, 500, 'gcash', 'provider-down-1'), 502, 'PAYMENT_PROVIDER_UNAVAILABLE');

    $cashIn = CashIn::query()->sole();
    expect($cashIn->status)->toBe(CashInStatus::Failed)
        ->and($cashIn->failure_reason)->toBe('provider_unavailable')
        ->and($cashIn->request_key)->toBe('provider-down-1')
        ->and(WF::state())->toBe($before);
});

it('replays a key whose checkout failed with the same failed record and no second provider call', function () {
    $this->gateway->checkoutDown = true;
    $user = PF::tierOne();
    PF::cashIn($user, 500, 'gcash', 'provider-down-2');
    $this->gateway->checkoutDown = false;

    $replay = PF::cashIn($user, 500, 'gcash', 'provider-down-2')->assertOk();

    expect($replay->json('data.status'))->toBe('failed')
        ->and(CashIn::query()->count())->toBe(1)
        ->and($this->gateway->checkoutCalls)->toBe(1);
    PF::cashIn($user, 500, 'gcash', 'provider-down-3')->assertCreated();
});

it('keeps the cash-in as failed with provider_error when the checkout fails in any other way, and replays that record', function () {
    $this->gateway->checkoutThrows = new RuntimeException('Malformed provider answer');
    $user = PF::tierOne();
    $before = WF::state();

    PF::cashIn($user, 500, 'gcash', 'provider-error-1')->assertStatus(500);

    $cashIn = CashIn::query()->sole();
    expect($cashIn->status)->toBe(CashInStatus::Failed)
        ->and($cashIn->failure_reason)->toBe('provider_error')
        ->and($cashIn->checkout_url)->toBeNull()
        ->and(WF::state())->toBe($before);

    $this->gateway->checkoutThrows = null;
    $replay = PF::cashIn($user, 500, 'gcash', 'provider-error-1')->assertOk();

    expect($replay->json('data.status'))->toBe('failed')
        ->and($replay->json('data.failure_reason'))->toBe('provider_error')
        ->and($this->gateway->checkoutCalls)->toBe(1);
});

it('does not count a failed checkout as unpaid', function () {
    $this->gateway->checkoutDown = true;
    $user = PF::tierOne();
    foreach (range(1, 3) as $i) {
        PF::cashIn($user, 100);
    }
    $this->gateway->checkoutDown = false;

    PF::cashIn($user, 100)->assertCreated();
});

it('shows the caller their own cash-in', function () {
    $user = PF::tierOne();
    $ulid = PF::cashIn($user, 500)->json('data.ulid');

    $response = PF::showCashIn($user, $ulid)->assertOk();

    expect(array_keys($response->json('data')))->toContain(...CASH_IN_KEYS)
        ->and($response->json('data'))->toMatchArray(['ulid' => $ulid, 'status' => 'pending', 'points' => 500]);
});

it('shows a paid cash-in with its paid_at for the app\'s poll', function () {
    $user = PF::tierOne();
    $cashIn = WF::fund($user, 500);

    $response = PF::showCashIn($user, $cashIn)->assertOk();

    expect($response->json('data.status'))->toBe('paid')
        ->and($response->json('data.paid_at'))->toBe($cashIn->paid_at->utc()->toIso8601ZuluString());
});

it('answers 404 for another user\'s or an unknown cash-in', function () {
    $owner = PF::tierOne();
    $ulid = PF::cashIn($owner, 500)->json('data.ulid');

    assertErrorShape(PF::showCashIn(PF::tierOne(), $ulid), 404, 'NOT_FOUND');
    assertErrorShape(PF::showCashIn($owner, '01JCB2H6N8Q0S2U4W6Y8A0C2E4'), 404, 'NOT_FOUND');
});

it('lets a suspended user poll a cash-in, and polls work while payments are not live', function () {
    $user = PF::tierOne();
    $cashIn = PF::pendingCashIn($user, 500);
    R::suspend($user);
    PF::live(false);

    PF::showCashIn($user, $cashIn)->assertOk()->assertJsonPath('data.status', 'pending');
});

it('throttles cash-in requests to 10 an hour per user', function () {
    $user = PF::tierOne();

    foreach (range(1, 10) as $i) {
        expect(PF::cashIn($user, 500, 'gcash', 'throttle-key-1')->status())->toBeIn([200, 201]);
    }

    AuthFixtures::assertThrottled(PF::cashIn($user, 500, 'gcash', 'throttle-key-1'));
    PF::cashIn(PF::tierOne(), 500)->assertCreated();
});

it('needs a token', function () {
    assertErrorShape($this->postJson('/api/v1/wallet/cash-ins', ['points' => 500, 'channel' => 'gcash'], ['Idempotency-Key' => PF::key()]), 401, 'UNAUTHENTICATED');
});

it('writes no ledger row for any cash-in request, whatever the outcome', function () {
    $user = PF::tierOne();
    PF::cashIn($user, 500)->assertCreated();
    PF::cashIn($user, 49);
    $this->gateway->checkoutDown = true;
    PF::cashIn($user, 500);

    expect(LedgerEntry::query()->whereNotNull('cash_in_id')->count())->toBe(0);
});

<?php

use App\Enums\CashInStatus;
use App\Jobs\ExpireCashIns;
use App\Models\CashIn;
use App\Payments\FakeGateway;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Fix round 1 (9a) E9, security M1: a failed or expired checkout can still be
| paid (0009 D8, paid wins) until its expiry grace has passed, so it counts
| towards the daily maximum and the unpaid-checkout limit until then. The
| provider checkout never outlives the cash-in's expires_at.
*/

beforeEach(function () {
    PF::boot('wallet.cash-ins.store');
    $this->gateway = RecordingGateway::install();
});

function cancelCheckout(string $ulid): CashIn
{
    $cashIn = CashIn::query()->where('ulid', $ulid)->sole();
    PF::checkoutEvent($cashIn, 'checkout.failed')[0]->assertOk();

    return $cashIn->fresh();
}

it('refuses a fourth checkout while three cancelled ones can still be paid', function () {
    $user = PF::tierOne();
    foreach (range(1, 3) as $i) {
        expect(cancelCheckout(PF::cashIn($user, 100)->assertCreated()->json('data.ulid'))->status)->toBe(CashInStatus::Failed);
    }

    $response = PF::cashIn($user, 100);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors.limit'))->toBe('max_pending_cash_ins')
        ->and(PF::wallet($user)->json('data.cash_in.blocked_reason'))->toBe('limit_reached');
});

it('tells the user that a cancelled or declined checkout counts until shortly after it expires', function () {
    $user = PF::tierOne();
    foreach (range(1, 3) as $i) {
        cancelCheckout(PF::cashIn($user, 100)->assertCreated()->json('data.ulid'));
    }

    expect(PF::cashIn($user, 100)->json('message'))
        ->toBe('You can have at most 3 unpaid checkouts. A cancelled or declined checkout counts until shortly after it expires.');
});

it('refuses passing the daily maximum through cancelled checkouts, and still credits one paid later', function () {
    $user = PF::tierOne();
    $first = cancelCheckout(PF::cashIn($user, 10000)->assertCreated()->json('data.ulid'));
    cancelCheckout(PF::cashIn($user, 10000)->assertCreated()->json('data.ulid'));

    $response = PF::cashIn($user, 10000);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors.limit'))->toBe('cash_in_daily_max');

    PF::checkoutEvent($first)[0]->assertOk();
    expect($first->fresh()->status)->toBe(CashInStatus::Paid)
        ->and(WF::wallet($user)->available)->toBe(10000);
    PF::assertLedgerClean();
});

it('counts an expired checkout until its expiry grace has passed', function () {
    $this->freezeSecond();
    W::setSetting('limits', 'max_pending_cash_ins', 1);
    $user = PF::tierOne();
    PF::pendingCashIn($user, 100, ['status' => CashInStatus::Expired, 'failure_reason' => 'expired', 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES - 1)]);

    assertErrorShape(PF::cashIn($user, 100), 409, 'LIMIT_REACHED');

    $this->travel(2)->minutes();

    PF::cashIn($user, 100)->assertCreated();
});

it('does not count a checkout the provider never opened', function () {
    W::setSetting('limits', 'max_pending_cash_ins', 1);
    $user = PF::tierOne();
    PF::pendingCashIn($user, 100, ['status' => CashInStatus::Failed, 'failure_reason' => 'provider_unavailable', 'provider_ref' => null]);

    PF::cashIn($user, 100)->assertCreated();
});

it('ends the fake checkout and its signed page at the cash-in\'s expires_at', function () {
    $this->freezeSecond();
    W::setSetting('timers', 'cash_in_expiry_minutes', 15);
    $user = PF::tierOne();

    $data = PF::cashIn($user, 500)->assertCreated()->json('data');
    $checkout = app(FakeGateway::class)->createCheckout(CashIn::query()->where('ulid', $data['ulid'])->sole());

    parse_str((string) parse_url($data['checkout_url'], PHP_URL_QUERY), $query);
    expect($checkout->expiresAt->equalTo(now()->addMinutes(15)))->toBeTrue()
        ->and((int) $query['expires'])->toBe(now()->addMinutes(15)->getTimestamp())
        ->and($data['expires_at'])->toBe(now()->addMinutes(15)->toIso8601ZuluString());
});

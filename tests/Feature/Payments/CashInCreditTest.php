<?php

use App\Enums\CashInStatus;
use App\Jobs\ReprocessPaymentWebhooks;
use App\Models\CashIn;
use App\Models\PaymentWebhook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 7 (golden rule 9, D8): a verified checkout event credits the
| cash-in exactly once, in one transaction with the status change.
|
| Contract assumed:
|   checkout.paid: amount must equal amount_charged_centavos (else error "amount_mismatch",
|     processed, no credit); pending|expired|failed → paid with paid_at = the event's
|     "created" time, WalletService::creditCashIn in the same transaction, cash_in_paid notice
|     after commit; already paid → no-op. Unknown ref → error "unknown_ref", processed, 200.
|   checkout.failed / checkout.expired: pending → failed / expired; paid never goes back.
|   A processing exception rolls everything back, then attempts + 1 and error are written
|   separately; the webhook still answers 200. ReprocessPaymentWebhooks (every 5 minutes)
|   retries verified, unprocessed events older than 2 minutes with attempts < 10.
| Every money test: boundary group of exactly +points, a retry changes nothing, ledger:check
| clean, and a forced failure after the credit rolls back status and ledger together.
*/

beforeEach(fn () => PF::boot('webhooks.store'));

/**
 * @return array{0: User, 1: CashIn}
 */
function creditCase(int $points = 500, array $attributes = []): array
{
    $user = PF::tierOne();

    return [$user, PF::pendingCashIn($user, $points, $attributes)];
}

function reprocessWebhooks(): void
{
    app()->call([new ReprocessPaymentWebhooks, 'handle']);
}

function assertCreditedOnce(User $user, CashIn $cashIn, int $points): void
{
    $groups = PF::groups($cashIn);
    expect($cashIn->fresh()->status)->toBe(CashInStatus::Paid)
        ->and($groups)->toHaveCount(1)
        ->and(WF::legs($groups[0]))->toBe([['cash_in', $user->id, 'available', $points, $points]])
        ->and(WF::groupSum($groups[0]))->toBe($points)
        ->and(WF::keys($groups[0]))->toBe(["cashin:{$cashIn->id}:1"])
        ->and(A::noticeCount($user, 'cash_in_paid'))->toBe(1);
    PF::assertLedgerClean();
}

it('credits a paid checkout once: status paid at the event time, +points to available, lifetime_cash_in, one notice', function () {
    $this->freezeSecond();
    [$user, $cashIn] = creditCase(500);
    $created = now()->subMinutes(10)->getTimestamp();

    PF::checkoutEvent($cashIn, created: $created)[0]->assertOk();

    assertCreditedOnce($user, $cashIn, 500);
    $wallet = WF::wallet($user);
    expect($cashIn->fresh()->paid_at->getTimestamp())->toBe($created)
        ->and($wallet->available)->toBe(500)
        ->and($wallet->lifetime_cash_in)->toBe(500)
        ->and($wallet->locked)->toBe(0)
        ->and($wallet->pending_cash_out)->toBe(0);
});

it('changes nothing when the same event arrives again', function () {
    [$user, $cashIn] = creditCase();
    [, $id] = PF::checkoutEvent($cashIn);
    $before = PF::state();

    PF::checkoutEvent($cashIn, id: $id)[0]->assertOk();

    expect(PF::state())->toBe($before);
    assertCreditedOnce($user, $cashIn, 500);
});

it('credits once when a second paid event with another id arrives for the same ref', function () {
    [$user, $cashIn] = creditCase();
    PF::checkoutEvent($cashIn)[0]->assertOk();

    PF::checkoutEvent($cashIn)[0]->assertOk();

    expect(PaymentWebhook::query()->count())->toBe(2)
        ->and(PaymentWebhook::query()->whereNull('processed_at')->count())->toBe(0);
    assertCreditedOnce($user, $cashIn, 500);
});

it('credits a paid event for a cash-in already :dataset, because the money was taken (D8)', function (CashInStatus $status) {
    [$user, $cashIn] = creditCase(500, ['status' => $status, 'failure_reason' => $status === CashInStatus::Expired ? 'expired' : 'declined']);

    PF::checkoutEvent($cashIn)[0]->assertOk();

    assertCreditedOnce($user, $cashIn, 500);
})->with([CashInStatus::Expired, CashInStatus::Failed]);

it('keeps a paid cash-in paid when a :dataset event arrives after it', function (string $type) {
    [$user, $cashIn] = creditCase();
    PF::checkoutEvent($cashIn)[0]->assertOk();

    PF::checkoutEvent($cashIn, $type)[0]->assertOk();

    assertCreditedOnce($user, $cashIn, 500);
})->with(['checkout.failed', 'checkout.expired']);

it('marks a pending cash-in :dataset with no ledger row', function (string $type, CashInStatus $status) {
    [$user, $cashIn] = creditCase();
    $before = WF::state();

    PF::checkoutEvent($cashIn, $type)[0]->assertOk();

    expect($cashIn->fresh()->status)->toBe($status)
        ->and($cashIn->fresh()->failure_reason)->not->toBeNull()
        ->and(WF::state())->toBe($before)
        ->and(A::noticeCount($user, 'cash_in_paid'))->toBe(0);
})->with([
    'failed' => ['checkout.failed', CashInStatus::Failed],
    'expired' => ['checkout.expired', CashInStatus::Expired],
]);

it('refuses to credit an amount off by one centavo: error amount_mismatch, processed, no money (:dataset)', function (int $delta) {
    [$user, $cashIn] = creditCase();
    $before = WF::state();

    PF::checkoutEvent($cashIn, amount: $cashIn->amount_charged_centavos + $delta)[0]->assertOk();

    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->error)->toBe('amount_mismatch')
        ->and($webhook->processed_at)->not->toBeNull()
        ->and($cashIn->fresh()->status)->toBe(CashInStatus::Pending)
        ->and(WF::state())->toBe($before)
        ->and(A::noticeCount($user, 'cash_in_paid'))->toBe(0);
})->with(['one under' => [-1], 'one over' => [1]]);

it('records an unknown ref as an error, processed, with 200', function () {
    $before = WF::state();

    PF::event('checkout.paid', ['ref' => 'fake_chk_01JCB2H6N8Q0S2U4W6Y8A0C2E4', 'amount_centavos' => 51250])[0]->assertOk()->assertExactJson(['received' => true]);

    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->error)->toBe('unknown_ref')
        ->and($webhook->processed_at)->not->toBeNull()
        ->and(WF::state())->toBe($before);
});

it('still credits the real event after a forged one claimed its id first (Q11)', function () {
    [$user, $cashIn] = creditCase();
    $id = 'evt_fake_01JCE3T5V7X9Z1B3D5F7H9K1M3';
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos], id: $id);
    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);
    expect(PF::groups($cashIn))->toBe([]);

    PF::checkoutEvent($cashIn, id: $id)[0]->assertOk();

    assertCreditedOnce($user, $cashIn, 500);
    expect(PaymentWebhook::query()->where('event_id', $id)->sole()->signature_valid)->toBeTrue();
});

it('rolls back the status change and the credit together when processing fails after the credit, then the sweeper credits once', function () {
    [$user, $cashIn] = creditCase();
    PF::failOnce(PaymentWebhook::class, 'updating');

    PF::checkoutEvent($cashIn)[0]->assertOk()->assertExactJson(['received' => true]);

    $webhook = PaymentWebhook::query()->sole();
    expect($webhook->attempts)->toBe(1)
        ->and($webhook->error)->not->toBeNull()
        ->and($webhook->processed_at)->toBeNull()
        ->and($cashIn->fresh()->status)->toBe(CashInStatus::Pending)
        ->and(PF::groups($cashIn))->toBe([])
        ->and(WF::wallet($user)->available)->toBe(0)
        ->and(A::noticeCount($user, 'cash_in_paid'))->toBe(0);

    $this->travel(3)->minutes();
    reprocessWebhooks();
    reprocessWebhooks();

    assertCreditedOnce($user, $cashIn, 500);
    expect($webhook->fresh()->processed_at)->not->toBeNull();
});

it('leaves an event younger than 2 minutes to its queued job', function () {
    [, $cashIn] = creditCase();
    PF::failOnce(PaymentWebhook::class, 'updating');
    PF::checkoutEvent($cashIn)[0]->assertOk();

    $this->travel(90)->seconds();
    reprocessWebhooks();

    expect($cashIn->fresh()->status)->toBe(CashInStatus::Pending);
});

it('stops retrying an event after 10 attempts', function () {
    [, $cashIn] = creditCase();
    PF::failOnce(PaymentWebhook::class, 'updating');
    PF::checkoutEvent($cashIn)[0]->assertOk();
    PaymentWebhook::query()->update(['attempts' => 10]);

    $this->travel(3)->minutes();
    reprocessWebhooks();

    expect($cashIn->fresh()->status)->toBe(CashInStatus::Pending);
});

it('never reprocesses a forged event', function () {
    [, $cashIn] = creditCase();
    [$raw] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos]);
    PF::postRaw($raw, PF::sign($raw, secret: 'whsec_forger'))->assertStatus(401);

    $this->travel(10)->minutes();
    reprocessWebhooks();

    expect($cashIn->fresh()->status)->toBe(CashInStatus::Pending)
        ->and(PF::groups($cashIn))->toBe([]);
});

it('credits a stored verified event that was never processed when the sweeper runs', function () {
    [$user, $cashIn] = creditCase();
    [$raw, , $id] = PF::fakeWebhook('checkout.paid', ['ref' => $cashIn->provider_ref, 'amount_centavos' => $cashIn->amount_charged_centavos]);
    $webhook = PaymentWebhook::factory()->create([
        'provider' => 'fake', 'event_id' => $id, 'event_type' => 'checkout.paid', 'signature_valid' => true,
        'payload' => json_decode($raw, true), 'processed_at' => null,
    ]);
    DB::table('payment_webhooks')->where('id', $webhook->id)->update(['created_at' => now()->subMinutes(5)]);

    reprocessWebhooks();

    assertCreditedOnce($user, $cashIn, 500);
});

it('credits only the cash-in of the ref, never another user\'s', function () {
    [$user, $cashIn] = creditCase(500);
    [$other, $otherCashIn] = creditCase(700);

    PF::checkoutEvent($cashIn)[0]->assertOk();

    assertCreditedOnce($user, $cashIn, 500);
    expect($otherCashIn->fresh()->status)->toBe(CashInStatus::Pending)
        ->and(WF::wallet($other)->available)->toBe(0);
});

it('shows the paid cash-in on the app\'s poll right after the webhook', function () {
    [$user, $cashIn] = creditCase();

    PF::checkoutEvent($cashIn)[0]->assertOk();

    PF::showCashIn($user, $cashIn)->assertOk()->assertJsonPath('data.status', 'paid');
    PF::wallet($user)->assertOk()->assertJsonPath('data.available', 500);
});

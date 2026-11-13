<?php

use App\Enums\CashOutStatus;
use App\Jobs\ProcessCashOut;
use App\Models\CashOut;
use App\Models\LedgerEntry;
use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8 (Q6, Q9, Q16, D12, D15): POST /api/v1/wallet/cash-outs and GET /api/v1/wallet/cash-outs/{ulid}.
|
| Contract assumed (plan "Request / response shapes"):
|   POST {points, payout_account: ulid} + Idempotency-Key → 201
|     {data: {ulid, points, fee, net_amount, channel, account_number_masked, status, failure_reason, paid_at, created_at}}
|   status shown: requested, processing (held is shown as processing, Q7), paid, failed, refunded (= reversed).
|   fee = fees.cash_out_fee at request time, net_amount = points − fee; account snapshot copied
|   server-side. Errors: 422 on points (below fees.cash_out_min, above limits.cash_out_max) and on
|   payout_account (unknown, another user's, deleted, or its name no longer the legal name after
|   trim / space collapse / case fold); 403 TIER_TOO_LOW, ACCOUNT_SUSPENDED, REVERIFY_REQUIRED;
|   409 INSUFFICIENT_POINTS, CASH_OUT_FROZEN (no row), LIMIT_REACHED {limit: cash_outs_per_day},
|   PAYOUT_ACCOUNT_COOLING_DOWN {available_at}, IDEMPOTENCY_CONFLICT; 503 PAYMENTS_NOT_LIVE.
|   Cash-outs per Manila day count every status except reversed (Q6). ProcessCashOut is queued
|   after commit. Routes api.v1.wallet.cash-outs.store / .show; throttle cash-outs 5 per hour.
*/

beforeEach(function () {
    PF::boot('wallet.cash-outs.store', 'wallet.cash-outs.show');
    Queue::fake();
});

const CASH_OUT_KEYS = ['ulid', 'points', 'fee', 'net_amount', 'channel', 'account_number_masked', 'status', 'failure_reason', 'paid_at', 'created_at'];

it('moves the points into pending_cash_out, snapshots the account and queues the payout', function () {
    $this->freezeSecond();
    [$user, $account] = PF::tierTwoWithAccount(2000);

    $response = PF::cashOut($user, 1000, $account, 'cash-out-key-1')->assertCreated();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(CASH_OUT_KEYS)
        ->and($response->json('data'))->toMatchArray([
            'points' => 1000, 'fee' => 15, 'net_amount' => 985, 'channel' => 'gcash', 'account_number_masked' => '•••• 4567',
            'status' => 'requested', 'failure_reason' => null, 'paid_at' => null, 'created_at' => now()->utc()->toIso8601ZuluString(),
        ]);

    $cashOut = CashOut::query()->where('ulid', $response->json('data.ulid'))->sole();
    expect($cashOut->status)->toBe(CashOutStatus::Requested)
        ->and($cashOut->user_id)->toBe($user->id)
        ->and($cashOut->payout_account_id)->toBe($account->id)
        ->and($cashOut->account_number)->toBe(PF::NUMBER)
        ->and($cashOut->account_name)->toBe($user->legal_name)
        ->and($cashOut->request_key)->toBe('cash-out-key-1')
        ->and($cashOut->attempt)->toBe(0);

    $groups = PF::groups($cashOut);
    expect($groups)->toHaveCount(1)
        ->and(WF::legs($groups[0]))->toBe([
            ['cash_out', $user->id, 'available', -1000, 1000],
            ['cash_out', $user->id, 'pending_cash_out', 1000, 1000],
        ])
        ->and(WF::groupSum($groups[0]))->toBe(0)
        ->and(WF::keys($groups[0]))->toBe(["cashout:{$cashOut->id}:request:1", "cashout:{$cashOut->id}:request:2"])
        ->and(PF::balances($user))->toBe(['available' => 1000, 'locked' => 0, 'pending_cash_out' => 1000]);
    Queue::assertPushed(ProcessCashOut::class, 1);
    PF::assertLedgerClean();
});

it('replays the same key and body with 200, one debit and one queued payout', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $first = PF::cashOut($user, 1000, $account, 'cash-out-key-2')->assertCreated();
    $before = WF::state();

    $second = PF::cashOut($user, 1000, $account, 'cash-out-key-2')->assertOk();

    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and(CashOut::query()->count())->toBe(1)
        ->and(WF::state())->toBe($before);
    Queue::assertPushed(ProcessCashOut::class, 1);
});

it('replays a stored request with 200 even when the user is now :dataset, writing nothing', function (Closure $change) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $first = PF::cashOut($user, 1000, $account, 'cash-out-key-replay')->assertCreated();
    $change($user);
    $before = WF::state();

    $second = PF::cashOut($user, 1000, $account, 'cash-out-key-replay')->assertOk();

    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and(CashOut::query()->count())->toBe(1)
        ->and(WF::state())->toBe($before);
})->with([
    'below tier 2' => [fn (User $u) => $u->forceFill(['tier' => 1])->save()],
    'due for re-verification' => [fn (User $u) => $u->forceFill(['reverify_required_at' => now()])->save()],
]);

it('still refuses a replay from a suspended user, since every write route is closed to them (Q16)', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    PF::cashOut($user, 1000, $account, 'cash-out-key-suspended')->assertCreated();
    R::suspend($user);

    assertErrorShape(PF::cashOut($user, 1000, $account, 'cash-out-key-suspended'), 403, 'ACCOUNT_SUSPENDED');
    expect(CashOut::query()->count())->toBe(1);
});

it('refuses the same key with another body as 409 IDEMPOTENCY_CONFLICT (:dataset)', function (Closure $body) {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $other = PF::account($user, '09181234567');
    PF::cashOut($user, 1000, $account, 'cash-out-key-3')->assertCreated();
    $before = WF::state();

    [$points, $target] = $body($account, $other);

    assertErrorShape(PF::cashOut($user, $points, $target, 'cash-out-key-3'), 409, 'IDEMPOTENCY_CONFLICT');
    expect(WF::state())->toBe($before)->and(CashOut::query()->count())->toBe(1);
})->with([
    'other points' => [fn ($a, $o) => [1001, $a]],
    'other account' => [fn ($a, $o) => [1000, $o]],
]);

it('requires a well-formed Idempotency-Key header (:dataset)', function (?string $key) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    app('auth')->forgetGuards();
    $headers = $key === null ? [] : ['Idempotency-Key' => $key];

    $response = $this->withToken(AuthFixtures::token($user))->postJson('/api/v1/wallet/cash-outs', ['points' => 1000, 'payout_account' => $account->ulid], $headers);

    assertErrorShape($response, 422, 'VALIDATION_FAILED');
    expect(CashOut::query()->count())->toBe(0);
})->with(['missing' => [null], 'too short' => ['abc1234'], 'bad characters' => ['bad key!']]);

it('refuses tier 1 with 403 TIER_TOO_LOW', function () {
    $user = PF::tierOne(2000);
    $account = PF::account($user, name: 'Rosa Maria Dumaguete');

    assertErrorShape(PF::cashOut($user, 1000, $account), 403, 'TIER_TOO_LOW');
    expect(CashOut::query()->count())->toBe(0);
});

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED (Q16)', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    R::suspend($user);

    assertErrorShape(PF::cashOut($user, 1000, $account), 403, 'ACCOUNT_SUSPENDED');
    expect(CashOut::query()->count())->toBe(0);
});

it('refuses a user due for re-verification with 403 REVERIFY_REQUIRED', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['reverify_required_at' => now()])->save();

    assertErrorShape(PF::cashOut($user, 1000, $account), 403, 'REVERIFY_REQUIRED');
    expect(CashOut::query()->count())->toBe(0);
});

it('refuses a frozen wallet with 409 CASH_OUT_FROZEN and leaves no row', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    WF::freezeCashOut($user);
    $before = PF::state();

    assertErrorShape(PF::cashOut($user, 1000, $account), 409, 'CASH_OUT_FROZEN');

    expect(PF::state())->toBe($before);
    Queue::assertNotPushed(ProcessCashOut::class);
});

it('refuses more than the available points with 409 INSUFFICIENT_POINTS and leaves no row', function () {
    [$user, $account] = PF::tierTwoWithAccount(999);
    $before = PF::state();

    assertErrorShape(PF::cashOut($user, 1000, $account), 409, 'INSUFFICIENT_POINTS');

    expect(PF::state())->toBe($before);
});

it('does not count locked points as available', function () {
    [$user, $account] = PF::tierTwoWithAccount(1500);
    WF::service()->lockForTask(WF::task($user, 600));

    assertErrorShape(PF::cashOut($user, 1000, $account), 409, 'INSUFFICIENT_POINTS');
    PF::cashOut($user, 900, $account)->assertCreated();
});

it('refuses points out of range with 422 on points (:dataset)', function (mixed $points) {
    [$user, $account] = PF::tierTwoWithAccount(20000);

    AuthFixtures::assertValidationError(PF::cashOut($user, $points, $account), 'points');
    expect(CashOut::query()->count())->toBe(0);
})->with(['99 (below fees.cash_out_min)' => [99], '10001 (above limits.cash_out_max)' => [10001], 'zero' => [0], 'a fraction' => [150.5], 'missing' => [null]]);

it('accepts the minimum and the maximum', function () {
    W::setSetting('fees', 'cash_outs_per_day', 2);
    [$user, $account] = PF::tierTwoWithAccount(20000);

    PF::cashOut($user, 100, $account)->assertCreated()->assertJsonPath('data.net_amount', 85);
    PF::cashOut($user, 10000, $account)->assertCreated();
});

it('takes the fee from the settings at request time and keeps it on the row (D15)', function () {
    W::setSetting('fees', 'cash_out_fee', 20);
    [$user, $account] = PF::tierTwoWithAccount(2000);

    $response = PF::cashOut($user, 1000, $account)->assertCreated();

    expect($response->json('data'))->toMatchArray(['fee' => 20, 'net_amount' => 980]);
    W::setSetting('fees', 'cash_out_fee', 25);
    expect(CashOut::query()->sole()->fee)->toBe(20)
        ->and(PF::showCashOut($user, $response->json('data.ulid'))->json('data.fee'))->toBe(20);
});

it('reads the minimum and maximum from the settings', function () {
    W::setSetting('fees', 'cash_out_min', 200);
    W::setSetting('limits', 'cash_out_max', 500);
    [$user, $account] = PF::tierTwoWithAccount(2000);

    AuthFixtures::assertValidationError(PF::cashOut($user, 199, $account), 'points');
    AuthFixtures::assertValidationError(PF::cashOut($user, 501, $account), 'points');
    PF::cashOut($user, 500, $account)->assertCreated();
});

it('refuses a second cash-out the same Manila day with 409 LIMIT_REACHED cash_outs_per_day', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    PF::cashOut($user, 1000, $account)->assertCreated();

    $response = PF::cashOut($user, 500, $account);

    assertErrorShape($response, 409, 'LIMIT_REACHED');
    expect($response->json('errors'))->toMatchArray(['limit' => 'cash_outs_per_day', 'max' => 1])
        ->and(CashOut::query()->count())->toBe(1);
});

it('counts today\'s :dataset cash-out towards the daily limit', function (CashOutStatus $status) {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    PF::cashOutIn($status, $user, $account, 500);

    assertErrorShape(PF::cashOut($user, 500, $account), 409, 'LIMIT_REACHED');
})->with(fn () => [CashOutStatus::Requested, CashOutStatus::Held, CashOutStatus::Processing, CashOutStatus::Failed, CashOutStatus::Paid]);

it('allows another cash-out the same day after a reversed one (Q6)', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $reversed = PF::requestedCashOut($user, $account, 500);
    WF::service()->reverseCashOut($reversed);
    $reversed->forceFill(['status' => CashOutStatus::Reversed, 'reversed_at' => now()])->save();

    PF::cashOut($user, 500, $account)->assertCreated();
});

it('starts a new cash-out day at midnight Manila (16:00 UTC)', function () {
    $this->travelTo(Carbon::parse('2026-11-12 15:00:00', 'UTC'));
    [$user, $account] = PF::tierTwoWithAccount(3000);
    PF::cashOut($user, 500, $account)->assertCreated();

    $this->travelTo(Carbon::parse('2026-11-12 15:59:59', 'UTC'));
    assertErrorShape(PF::cashOut($user, 500, $account), 409, 'LIMIT_REACHED');

    $this->travelTo(Carbon::parse('2026-11-12 16:00:00', 'UTC'));
    PF::cashOut($user, 500, $account)->assertCreated();
});

it('reads the daily count from fees.cash_outs_per_day', function () {
    W::setSetting('fees', 'cash_outs_per_day', 2);
    [$user, $account] = PF::tierTwoWithAccount(3000);
    PF::cashOut($user, 500, $account)->assertCreated();
    PF::cashOut($user, 500, $account)->assertCreated();

    assertErrorShape(PF::cashOut($user, 500, $account), 409, 'LIMIT_REACHED');
});

it('refuses a payout account the user cannot use with 422 on payout_account (:dataset)', function (Closure $target) {
    [$user] = PF::tierTwoWithAccount(2000);
    $account = $target($user);
    $before = PF::state();

    AuthFixtures::assertValidationError(PF::cashOut($user, 1000, $account), 'payout_account');

    expect(PF::state())->toBe($before);
})->with([
    'another user\'s' => [fn (User $u) => PF::tierTwoWithAccount()[1]],
    'deleted' => [function (User $u) {
        $account = PF::account($u, '09181234567');
        $account->delete();

        return $account;
    }],
    'unknown' => [fn () => '01JCC4K8P0R2T4V6X8Z0B2D4F6'],
    'not a ulid' => [fn () => '42'],
]);

it('refuses an account added less than the cooldown ago with 409 PAYOUT_ACCOUNT_COOLING_DOWN and its available_at (Q9)', function () {
    $this->freezeSecond();
    $user = PF::tierTwo(2000);
    $account = PF::account($user, hoursAgo: 23);

    $response = PF::cashOut($user, 1000, $account);

    assertErrorShape($response, 409, 'PAYOUT_ACCOUNT_COOLING_DOWN');
    expect($response->json('errors.available_at'))->toBe(now()->addHour()->utc()->toIso8601ZuluString())
        ->and(CashOut::query()->count())->toBe(0);
});

it('lets the account be used once exactly 24 hours have passed', function () {
    $this->freezeSecond();
    $user = PF::tierTwo(2000);
    $account = PF::account($user, hoursAgo: 24);

    PF::cashOut($user, 1000, $account)->assertCreated();
});

it('reads the cooldown from timers.payout_account_cooldown_hours', function () {
    W::setSetting('timers', 'payout_account_cooldown_hours', 48);
    $user = PF::tierTwo(2000);
    $account = PF::account($user, hoursAgo: 47);

    assertErrorShape(PF::cashOut($user, 1000, $account), 409, 'PAYOUT_ACCOUNT_COOLING_DOWN');
});

it('refuses an account whose name no longer matches the legal name after a re-verification', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $user->forceFill(['legal_name' => 'Rosa Maria Santos'])->save();
    $account->forceFill(['account_name' => 'Rosa Maria Dumaguete'])->save();

    AuthFixtures::assertValidationError(PF::cashOut($user, 1000, $account), 'payout_account');
    expect(CashOut::query()->count())->toBe(0);
});

it('matches the account name to the legal name ignoring case and extra spaces', function () {
    $user = PF::tierTwo(2000);
    $user->forceFill(['legal_name' => 'Rosa Maria Dumaguete'])->save();
    $account = PF::account($user, name: '  rosa   MARIA dumaguete ');

    PF::cashOut($user, 1000, $account)->assertCreated();
});

it('answers 503 PAYMENTS_NOT_LIVE while payments are not live, writing nothing (Q3)', function () {
    PF::live(false);
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $before = PF::state();

    assertErrorShape(PF::cashOut($user, 1000, $account), 503, 'PAYMENTS_NOT_LIVE');

    expect(PF::state())->toBe($before);
    Queue::assertNotPushed(ProcessCashOut::class);
});

it('rolls back the row and the debit together when the request fails after the debit, and the key can be used again', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $before = PF::state();
    PF::failAfterSql('/^insert into `ledger_entries`/');

    expect(PF::cashOut($user, 1000, $account, 'cash-out-key-9')->status())->toBe(500);

    expect(PF::state())->toBe($before);
    Queue::assertNotPushed(ProcessCashOut::class);
    PF::cashOut($user, 1000, $account, 'cash-out-key-9')->assertCreated();
    PF::assertLedgerClean();
});

it('shows the user their own cash-out with the status the app understands (:dataset)', function (CashOutStatus $status, string $shown) {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn($status, $user, $account, 1000, $status === CashOutStatus::Failed ? ['failure_reason' => 'account_invalid'] : []);

    $data = PF::showCashOut($user, $cashOut)->assertOk()->json('data');

    expect(array_keys($data))->toEqualCanonicalizing(CASH_OUT_KEYS)
        ->and($data['status'])->toBe($shown)
        ->and($data['account_number_masked'])->toBe('•••• 4567');
})->with(fn () => [
    'requested' => [CashOutStatus::Requested, 'requested'],
    'held (shown as processing, Q7)' => [CashOutStatus::Held, 'processing'],
    'processing' => [CashOutStatus::Processing, 'processing'],
    'failed' => [CashOutStatus::Failed, 'failed'],
    'paid' => [CashOutStatus::Paid, 'paid'],
    'reversed (shown as refunded)' => [CashOutStatus::Reversed, 'refunded'],
]);

it('shows a failure as a reason code, never the provider\'s text', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, ['failure_reason' => 'account_invalid']);

    expect(PF::showCashOut($user, $cashOut)->json('data.failure_reason'))->toBe('account_invalid');
});

it('never tells the user a held cash-out is under review', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'frozen']);

    $content = (string) PF::showCashOut($user, $cashOut)->getContent();

    expect($content)->not->toContain('held')->not->toContain('frozen')->not->toContain('review')->not->toContain('fraud');
});

it('answers 404 for another user\'s or an unknown cash-out', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);

    assertErrorShape(PF::showCashOut(PF::tierTwo(), $cashOut), 404, 'NOT_FOUND');
    assertErrorShape(PF::showCashOut($user, '01JCD1M3P5R7T9V1X3Z5B7D9F1'), 404, 'NOT_FOUND');
});

it('lets a suspended user follow their cash-out', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $cashOut = PF::requestedCashOut($user, $account, 1000);
    R::suspend($user);

    PF::showCashOut($user, $cashOut)->assertOk();
});

it('never sends the full account number, the account name or the legal name', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $store = PF::cashOut($user, 1000, $account)->assertCreated();

    foreach ([$store, PF::showCashOut($user, $store->json('data.ulid'))] as $response) {
        PF::assertPrivate($response, [PF::NUMBER, (string) $user->legal_name]);
    }
});

it('throttles cash-out requests to 5 an hour per user', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);

    foreach (range(1, 5) as $i) {
        expect(PF::cashOut($user, 1000, $account, 'throttle-cash-out')->status())->toBeIn([200, 201]);
    }

    AuthFixtures::assertThrottled(PF::cashOut($user, 1000, $account, 'throttle-cash-out'));
});

it('needs a token', function () {
    assertErrorShape($this->postJson('/api/v1/wallet/cash-outs', ['points' => 1000, 'payout_account' => '01JCC4K8P0R2T4V6X8Z0B2D4F6'], ['Idempotency-Key' => PF::key()]), 401, 'UNAUTHENTICATED');
});

it('writes exactly one ledger group per accepted request and none for a refused one', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    PF::cashOut($user, 50, $account);
    PF::cashOut($user, 5000, $account);
    PF::cashOut($user, 1000, $account)->assertCreated();
    PF::cashOut($user, 500, $account);

    expect(LedgerEntry::query()->whereNotNull('cash_out_id')->distinct()->count('group_ulid'))->toBe(1)
        ->and(PayoutAccount::query()->count())->toBe(1);
});

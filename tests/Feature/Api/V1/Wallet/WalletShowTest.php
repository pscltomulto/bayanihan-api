<?php

use App\Enums\CashOutStatus;
use App\Jobs\ExpireCashIns;
use App\Models\User;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TaskFixtures;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 4: GET /api/v1/wallet — balances and what the user may do now.
|
| Contract assumed (plan "Request / response shapes"):
|   {"data": {available, locked, pending_cash_out, payments_live,
|     cash_in:  {allowed, blocked_reason, min, max, left_today},
|     cash_out: {allowed, blocked_reason, min, max, fee, left_today}}}
|   cash_in.left_today  = limits.cash_in_daily_max − today's (Manila) paid + pending cash-in points
|   cash_out.left_today = fees.cash_outs_per_day − today's cash-outs other than reversed ones (Q6)
|   blocked_reason ∈ payments_not_live, tier_too_low, suspended, under_review (frozen),
|     reverify_required, limit_reached, no_payout_account; null when allowed.
| Route name api.v1.wallet.show.
*/

beforeEach(fn () => PF::boot('wallet.show'));

it('returns the balances of the wallet row and the cash rules of the settings', function () {
    [$user] = PF::tierTwoWithAccount(1250);

    $response = PF::wallet($user)->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(['available', 'locked', 'pending_cash_out', 'payments_live', 'cash_in', 'cash_out'])
        ->and($response->json('data'))->toMatchArray(['available' => 1250, 'locked' => 0, 'pending_cash_out' => 0, 'payments_live' => true])
        ->and($response->json('data.cash_in'))->toBe(['allowed' => true, 'blocked_reason' => null, 'min' => 50, 'max' => 10000, 'left_today' => 20000 - 1250])
        ->and($response->json('data.cash_out'))->toBe(['allowed' => true, 'blocked_reason' => null, 'min' => 100, 'max' => 10000, 'fee' => 15, 'left_today' => 1]);
});

it('shows locked and pending points as they stand in the wallet row', function () {
    [$user, $account] = PF::tierTwoWithAccount(2000);
    $task = WF::task($user, 300);
    WF::service()->lockForTask($task);
    PF::requestedCashOut($user, $account, 500);

    $data = PF::wallet($user)->assertOk()->json('data');
    $wallet = WF::wallet($user);

    expect($data['available'])->toBe($wallet->available)->toBe(2000 - 300 - 500)
        ->and($data['locked'])->toBe($wallet->locked)->toBe(300)
        ->and($data['pending_cash_out'])->toBe($wallet->pending_cash_out)->toBe(500);
});

it('reads the limits from the settings the owner set', function () {
    [$user] = PF::tierTwoWithAccount();
    W::setSetting('fees', 'cash_out_fee', 20);
    W::setSetting('limits', 'cash_in_max', 5000);
    W::setSetting('limits', 'cash_out_max', 7000);
    W::setSetting('fees', 'cash_outs_per_day', 2);

    $data = PF::wallet($user)->json('data');

    expect($data['cash_in']['max'])->toBe(5000)
        ->and($data['cash_out']['max'])->toBe(7000)
        ->and($data['cash_out']['fee'])->toBe(20)
        ->and($data['cash_out']['left_today'])->toBe(2);
});

it('counts today\'s pending and paid cash-ins against left_today, never failed or expired ones past their expiry grace', function () {
    $user = PF::tierOne();
    WF::fund($user, 3000);
    PF::pendingCashIn($user, 2000);
    PF::pendingCashIn($user, 700, ['status' => 'failed', 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES + 1)]);
    PF::pendingCashIn($user, 900, ['status' => 'expired', 'expires_at' => now()->subMinutes(ExpireCashIns::GRACE_MINUTES + 1)]);

    expect(PF::wallet($user)->json('data.cash_in.left_today'))->toBe(20000 - 3000 - 2000);
});

it('counts a cash-in paid yesterday in Manila as yesterday\'s', function () {
    $this->travelTo(now('Asia/Manila')->startOfDay()->addHours(10));
    $user = PF::tierOne();
    $old = WF::fund($user, 4000);
    $old->forceFill(['created_at' => now()->subDay(), 'paid_at' => now()->subDay()])->save();

    expect(PF::wallet($user)->json('data.cash_in.left_today'))->toBe(20000);
});

it('counts today\'s cash-outs against left_today but not a reversed one (Q6)', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    W::setSetting('fees', 'cash_outs_per_day', 3);
    PF::requestedCashOut($user, $account, 500);
    $reversed = PF::requestedCashOut($user, $account, 500);
    WF::service()->reverseCashOut($reversed);
    $reversed->forceFill(['status' => CashOutStatus::Reversed, 'reversed_at' => now()])->save();

    expect(PF::wallet($user)->json('data.cash_out.left_today'))->toBe(2);
});

it('blocks cash-in and cash-out with :dataset', function (Closure $arrange, ?string $cashIn, ?string $cashOut) {
    $user = $arrange();

    $data = PF::wallet($user)->assertOk()->json('data');

    expect($data['cash_in']['allowed'])->toBe($cashIn === null)
        ->and($data['cash_in']['blocked_reason'])->toBe($cashIn)
        ->and($data['cash_out']['allowed'])->toBe($cashOut === null)
        ->and($data['cash_out']['blocked_reason'])->toBe($cashOut);
})->with([
    'payments not live' => [function () {
        PF::live(false);

        return PF::tierTwoWithAccount(500)[0];
    }, 'payments_not_live', 'payments_not_live'],
    'tier 0' => [fn () => walletTierZero(), 'tier_too_low', 'tier_too_low'],
    'tier 1' => [fn () => PF::tierOne(500), null, 'tier_too_low'],
    'a suspended user' => [function () {
        [$user] = PF::tierTwoWithAccount(500);
        R::suspend($user);

        return $user;
    }, 'suspended', 'suspended'],
    'a cash-out freeze (shown as under review, never as fraud)' => [function () {
        [$user] = PF::tierTwoWithAccount(500);
        WF::freezeCashOut($user);

        return $user;
    }, null, 'under_review'],
    'a re-verification due' => [function () {
        [$user] = PF::tierTwoWithAccount(500);
        $user->forceFill(['reverify_required_at' => now()])->save();

        return $user;
    }, null, 'reverify_required'],
    'today\'s cash-out used' => [function () {
        [$user, $account] = PF::tierTwoWithAccount(2000);
        PF::requestedCashOut($user, $account, 500);

        return $user;
    }, null, 'limit_reached'],
    'no payout account' => [fn () => PF::tierTwo(500), null, 'no_payout_account'],
    'the daily cash-in maximum used' => [function () {
        [$user] = PF::tierTwoWithAccount();
        PF::pendingCashIn($user, 10000);
        PF::pendingCashIn($user, 10000);

        return $user;
    }, 'limit_reached', null],
    'three unpaid checkouts' => [function () {
        [$user] = PF::tierTwoWithAccount();
        PF::pendingCashIn($user, 100);
        PF::pendingCashIn($user, 100);
        PF::pendingCashIn($user, 100);

        return $user;
    }, 'limit_reached', null],
]);

function walletTierZero(): User
{
    return TaskFixtures::poster(0, 0);
}

it('lets a suspended user read the wallet', function () {
    $user = PF::tierOne(300);
    R::suspend($user);

    PF::wallet($user)->assertOk()->assertJsonPath('data.available', 300);
});

it('shows the wallet while payments are not live, with payments_live false', function () {
    PF::live(false);
    $user = PF::tierOne(300);

    PF::wallet($user)->assertOk()->assertJsonPath('data.payments_live', false)->assertJsonPath('data.available', 300);
});

it('only ever shows the caller\'s own wallet', function () {
    $user = PF::tierOne(300);
    PF::tierOne(9000);

    expect(PF::wallet($user)->json('data.available'))->toBe(300);
});

it('needs a token', function () {
    assertErrorShape($this->getJson('/api/v1/wallet'), 401, 'UNAUTHENTICATED');
});

it('sends no internal key, account number or legal name', function () {
    [$user] = PF::tierTwoWithAccount(500);

    PF::assertPrivate(PF::wallet($user), [PF::NUMBER, (string) $user->legal_name, $user->phone]);
});

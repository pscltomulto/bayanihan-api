<?php

use App\Enums\CashOutStatus;
use App\Models\PaymentWebhook;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 11 (privacy invariant): no Phase 9 API response contains a full
| payout account number, the account name, the legal name, the phone, a
| webhook payload, a provider secret, a cash-in's provider ref or request key,
| or another user's money record. Every new endpoint is called as its owner
| with a world holding all of those, and each show endpoint as another user.
*/

beforeEach(function () {
    PF::boot('wallet.show', 'wallet.history', 'wallet.cash-ins.store', 'wallet.cash-ins.show', 'wallet.cash-outs.store', 'wallet.cash-outs.show',
        'wallet.payout-accounts.index', 'wallet.payout-accounts.store', 'wallet.payout-accounts.update', 'webhooks.store');
    Queue::fake();
});

const SWEEP_PAYMENT_LEGAL_NAME = 'Wilhelmina Zamora Legalname';

const SWEEP_PAYMENT_NUMBER = '09178765432';

/**
 * @return array{user: User, other: User, responses: array<string, TestResponse>, show: list<string>, secrets: list<string>}
 */
function paymentSweepWorld(): array
{
    [$user, $account] = PF::tierTwoWithAccount(5000, SWEEP_PAYMENT_NUMBER);
    $user->forceFill(['legal_name' => SWEEP_PAYMENT_LEGAL_NAME])->save();
    $account->forceFill(['account_name' => SWEEP_PAYMENT_LEGAL_NAME])->save();
    $user = $user->fresh();
    $other = PF::tierTwo(100);

    $paidCashIn = PF::pendingCashIn($user, 500);
    PF::checkoutEvent($paidCashIn)[0]->assertOk();
    $cashIn = PF::cashIn($user, 700, 'maya', 'sweep-cash-in-key')->assertCreated();
    $cashOut = PF::cashOut($user, 1000, $account, 'sweep-cash-out-key')->assertCreated();
    $added = PF::addAccount($user, '09189999911', 'maya')->assertCreated();
    $failed = PF::cashOutIn(CashOutStatus::Failed, $user, $account, 300, ['failure_reason' => 'account_invalid', 'created_at' => now()->subDays(2)]);
    $webhook = PaymentWebhook::query()->firstOrFail();

    $responses = [
        'wallet' => PF::wallet($user),
        'history' => PF::history($user),
        'cash-in store' => $cashIn,
        'cash-in show (pending)' => PF::showCashIn($user, $cashIn->json('data.ulid')),
        'cash-in show (paid)' => PF::showCashIn($user, $paidCashIn),
        'cash-out store' => $cashOut,
        'cash-out show' => PF::showCashOut($user, $cashOut->json('data.ulid')),
        'cash-out show (failed)' => PF::showCashOut($user, $failed),
        'payout accounts' => PF::accounts($user),
        'payout account store' => $added,
        'payout account update' => PF::makeDefault($user, $added->json('data.ulid')),
    ];

    return [
        'user' => $user,
        'other' => $other,
        'responses' => $responses,
        'show' => [
            "/api/v1/wallet/cash-ins/{$cashIn->json('data.ulid')}",
            "/api/v1/wallet/cash-ins/{$paidCashIn->ulid}",
            "/api/v1/wallet/cash-outs/{$cashOut->json('data.ulid')}",
            "/api/v1/wallet/cash-outs/{$failed->ulid}",
        ],
        'secrets' => [
            SWEEP_PAYMENT_NUMBER, '0917876543', '09189999911', SWEEP_PAYMENT_LEGAL_NAME, 'Legalname', $user->phone,
            PF::SECRET, (string) $paidCashIn->provider_ref, 'sweep-cash-in-key', 'sweep-cash-out-key', $webhook->event_id,
        ],
    ];
}

it('keeps every secret out of every Phase 9 response of the owner', function () {
    $world = paymentSweepWorld();

    foreach ($world['responses'] as $name => $response) {
        expect($response->status())->toBeLessThan(300, $name);
        PF::assertPrivate($response, $world['secrets']);
    }
});

it('shows a masked number wherever an account appears', function () {
    $world = paymentSweepWorld();

    expect((string) json_encode($world['responses']['cash-out store']->json(), JSON_UNESCAPED_UNICODE))->toContain('•••• 5432')
        ->and((string) json_encode($world['responses']['payout accounts']->json(), JSON_UNESCAPED_UNICODE))->toContain('•••• 5432');
});

it('answers 404 to another user for every cash-in and cash-out', function () {
    $world = paymentSweepWorld();

    foreach ($world['show'] as $uri) {
        assertErrorShape(PF::api($world['other'], 'GET', $uri), 404, 'NOT_FOUND');
    }
});

it('never shows the owner\'s money in another user\'s wallet or history', function () {
    $world = paymentSweepWorld();

    $wallet = PF::wallet($world['other'])->assertOk();
    $history = PF::history($world['other'])->assertOk();

    expect($wallet->json('data.available'))->toBe(100)
        ->and($history->json('data'))->toHaveCount(1);
    PF::assertPrivate($history, $world['secrets']);
});

it('answers the provider with received only, never the stored payload', function () {
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500);

    [$response] = PF::checkoutEvent($cashIn);

    expect($response->json())->toBe(['received' => true]);
});

it('does not move the owner\'s balances by reading', function () {
    $world = paymentSweepWorld();
    $before = WF::state();

    PF::wallet($world['user']);
    PF::history($world['user']);

    expect(WF::state())->toBe($before);
});

<?php

use App\Enums\CashOutStatus;
use App\Jobs\ProcessCashOut;
use App\Services\Admin\FraudService;
use App\Services\CashOutService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\PaymentFixtures as PF;

/*
| Fix round 3 (9a) H4: freezing and unfreezing lock the users row first, then
| the cash-outs, then the wallet — the order claim and reinstatement use — so
| an unfreeze cannot deadlock against a claim of the same user's cash-out.
*/

beforeEach(function () {
    PF::boot();
    $this->staff = AF::staff('admin');
});

/**
 * @return list<string>
 */
function freezeLocks(Closure $action): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update') && preg_match('/from `(users|cash_outs|wallets)`/', $query->sql, $m) === 1) {
            $locks[] = $m[1];
        }
    });

    $action();

    return $locks;
}

it('locks the users row before the cash-outs and the wallet on unfreeze', function () {
    [$user, $account] = PF::tierTwoWithAccount(5000);
    PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => CashOutService::HELD_FROZEN]);
    PF::cashOutIn(CashOutStatus::Processing, $user, $account, 1000, ['outcome_unknown' => true, 'attempted_at' => now()->subHour()]);
    app(FraudService::class)->freezeCashOut($this->staff, $user, 'Checking a reported chargeback');
    Queue::fake([ProcessCashOut::class]);

    $locks = freezeLocks(fn () => app(FraudService::class)->unfreezeCashOut($this->staff, $user->fresh(), 'Chargeback cleared'));

    expect($locks[0] ?? null)->toBe('users')
        ->and(array_search('cash_outs', $locks, true))->toBeLessThan(array_search('wallets', $locks, true))
        ->and(array_search('users', $locks, true))->toBeLessThan(array_search('cash_outs', $locks, true));
});

it('locks the users row before the wallet on freeze', function () {
    [$user] = PF::tierTwoWithAccount(2000);

    $locks = freezeLocks(fn () => app(FraudService::class)->freezeCashOut($this->staff, $user, 'Checking a reported chargeback'));

    expect($locks[0] ?? null)->toBe('users')
        ->and($locks)->toContain('wallets');
});

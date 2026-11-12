<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Plan task 1 (Q4): the owner edits the Phase 9 settings on the settings page
| with the per-field and cross-field rules. The cross-field rules span two
| groups (fees and limits) and are checked against the stored values merged
| with the names sent; the error is keyed value.{name} on the name sent:
|   fees.cash_in_min ≤ limits.cash_in_max ≤ limits.cash_in_daily_max
|   fees.cash_out_min ≤ limits.cash_out_max
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    AF::confirmPassword();
});

function paymentSettingsPut(string $key, array $value): TestResponse
{
    return AF::send(test()->owner, 'PUT', "/admin/settings/{$key}", ['value' => $value, 'reason' => 'Payments pilot limits'], '/admin/settings');
}

function paymentSettingsStored(string $key): array
{
    return json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
}

it('lets the owner change each Phase 9 setting (:dataset)', function (string $group, string $name, int $value) {
    AF::assertFlashSuccess(paymentSettingsPut($group, [$name => $value]));

    expect(paymentSettingsStored($group)[$name])->toBe($value);
    $log = AF::logs('setting_change')->sole();
    expect($log->after)->toBe(["{$group}.{$name}" => $value]);
})->with([
    ['limits', 'cash_in_max', 5000],
    ['limits', 'cash_in_daily_max', 15000],
    ['limits', 'max_pending_cash_ins', 2],
    ['limits', 'cash_out_max', 8000],
    ['limits', 'max_payout_accounts', 2],
    ['limits', 'payout_max_retries', 5],
    ['timers', 'cash_in_expiry_minutes', 30],
    ['timers', 'payout_account_cooldown_hours', 48],
    ['timers', 'failed_payout_refund_hours', 12],
    ['fraud', 'fast_cash_out_hours', 12],
]);

it('refuses 0 where it would switch payments off (:dataset)', function (string $group, string $name) {
    $before = AF::stateWith('settings');

    paymentSettingsPut($group, [$name => 0])->assertSessionHasErrors("value.{$name}");

    expect(AF::stateWith('settings'))->toBe($before);
})->with([
    ['limits', 'cash_in_max'], ['limits', 'cash_in_daily_max'], ['limits', 'max_pending_cash_ins'],
    ['limits', 'cash_out_max'], ['limits', 'max_payout_accounts'],
    ['timers', 'cash_in_expiry_minutes'], ['timers', 'payout_account_cooldown_hours'], ['timers', 'failed_payout_refund_hours'],
    ['fraud', 'fast_cash_out_hours'],
]);

it('refuses a payment limit out of order with the stored values of the other group (:dataset)', function (string $group, array $value, string $error) {
    $before = AF::stateWith('settings');

    paymentSettingsPut($group, $value)->assertSessionHasErrors("value.{$error}");

    expect(AF::stateWith('settings'))->toBe($before);
})->with([
    'cash-in max below the cash-in minimum' => ['limits', ['cash_in_max' => 49], 'cash_in_max'],
    'cash-in minimum above the cash-in max' => ['fees', ['cash_in_min' => 10001], 'cash_in_min'],
    'cash-in max above the daily max' => ['limits', ['cash_in_max' => 20001], 'cash_in_max'],
    'daily max below the cash-in max' => ['limits', ['cash_in_daily_max' => 9999], 'cash_in_daily_max'],
    'cash-out max below the cash-out minimum' => ['limits', ['cash_out_max' => 99], 'cash_out_max'],
    'cash-out minimum above the cash-out max' => ['fees', ['cash_out_min' => 10001], 'cash_out_min'],
]);

it('refuses cash_in_min 60 once cash_in_max is 50, on the name sent', function () {
    AF::assertFlashSuccess(paymentSettingsPut('limits', ['cash_in_max' => 50]));

    paymentSettingsPut('fees', ['cash_in_min' => 60])->assertSessionHasErrors('value.cash_in_min');

    expect(paymentSettingsStored('fees')['cash_in_min'])->toBe(50);
});

it('accepts equal values at each payment limit boundary', function () {
    AF::assertFlashSuccess(paymentSettingsPut('limits', ['cash_in_max' => 20000, 'cash_in_daily_max' => 20000, 'cash_out_max' => 100]));
    AF::assertFlashSuccess(paymentSettingsPut('fees', ['cash_in_min' => 20000]));

    expect(paymentSettingsStored('limits'))->toMatchArray(['cash_in_max' => 20000, 'cash_in_daily_max' => 20000, 'cash_out_max' => 100])
        ->and(paymentSettingsStored('fees')['cash_in_min'])->toBe(20000);
});

it('accepts limits that are in order only together', function () {
    AF::assertFlashSuccess(paymentSettingsPut('limits', ['cash_in_max' => 30000, 'cash_in_daily_max' => 40000]));

    expect(paymentSettingsStored('limits'))->toMatchArray(['cash_in_max' => 30000, 'cash_in_daily_max' => 40000]);
});

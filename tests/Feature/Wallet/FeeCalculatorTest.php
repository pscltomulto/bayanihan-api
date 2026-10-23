<?php

use App\Models\Setting;
use App\Support\Settings;
use Tests\Support\WalletFixtures as W;

/*
| FeeCalculator reads the `fees` setting through the cached App\Support\Settings
| reader. Settings::get('group.key', $default) uses dot notation;
| Settings::flush() drops the cache (called after a setting row changes).
*/

beforeEach(fn () => W::boot());

function setFee(string $name, int $value): void
{
    $setting = Setting::query()->findOrFail('fees');
    $setting->forceFill(['value' => [$name => $value] + $setting->value])->save();
    Settings::flush();
}

it('charges the spec task fee for :dataset points', function (int $points, int $fee) {
    expect(W::fees()->taskFee($points))->toBe($fee);
})->with([
    [100, 10],
    [200, 10],
    [500, 25],
    [1000, 50],
    [50, 10],
    [199, 10],
    [210, 10],
    [220, 11],
    [5000, 250],
]);

it('always returns an integer task fee', function () {
    expect(W::fees()->taskFee(333))->toBeInt()->toBe(16);
});

it('reads the task fee rate from the fees setting', function () {
    setFee('rate_percent', 10);

    expect(W::fees()->taskFee(500))->toBe(50)
        ->and(W::fees()->taskFee(50))->toBe(10);
});

it('reads the task fee minimum from the fees setting', function () {
    setFee('min', 20);

    expect(W::fees()->taskFee(200))->toBe(20)
        ->and(W::fees()->taskFee(1000))->toBe(50);
});

it('caps the split fee at the worker share for :dataset', function (int $share, int $fee) {
    expect(W::fees()->splitFee($share))->toBe($fee);
})->with([
    [0, 0],
    [8, 8],
    [10, 10],
    [120, 10],
    [200, 10],
    [400, 20],
]);

it('reads the cash-out fee from the fees setting', function () {
    expect(W::fees()->cashOutFee())->toBe(15);

    setFee('cash_out_fee', 20);

    expect(W::fees()->cashOutFee())->toBe(20);
});

// ---------------------------------------------------------------------------
// App\Support\Settings
// ---------------------------------------------------------------------------

it('reads a setting value with dot notation', function () {
    expect(Settings::get('fees.rate_percent'))->toBe(5)
        ->and(Settings::get('fees.min'))->toBe(10)
        ->and(Settings::get('limits.task_min'))->toBe(50);
});

it('returns the default for a missing setting', function () {
    expect(Settings::get('fees.nope', 7))->toBe(7)
        ->and(Settings::get('nogroup.key'))->toBeNull();
});

it('serves cached values until the cache is flushed', function () {
    expect(Settings::get('fees.rate_percent'))->toBe(5);

    $setting = Setting::query()->findOrFail('fees');
    $setting->forceFill(['value' => ['rate_percent' => 10] + $setting->value])->save();

    expect(Settings::get('fees.rate_percent'))->toBe(5);

    Settings::flush();

    expect(Settings::get('fees.rate_percent'))->toBe(10);
});

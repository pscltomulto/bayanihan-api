<?php

use App\Models\Setting;
use App\Support\Settings;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

/**
 * Change a fees value behind the model's back (no model events, no version bump).
 */
function setFeeRaw(string $name, int $value): void
{
    $current = Setting::query()->findOrFail('fees')->value;
    DB::table('settings')->where('key', 'fees')->update(['value' => json_encode([$name => $value] + $current)]);
}

it('serves cached values until the cache is flushed', function () {
    expect(Settings::get('fees.rate_percent'))->toBe(5);

    setFeeRaw('rate_percent', 10);

    expect(Settings::get('fees.rate_percent'))->toBe(5);

    Settings::flush();

    expect(Settings::get('fees.rate_percent'))->toBe(10);
});

it('reloads after a setting is saved or deleted through the model', function () {
    expect(Settings::get('fees.rate_percent'))->toBe(5);

    $setting = Setting::query()->findOrFail('fees');
    $setting->forceFill(['value' => ['rate_percent' => 10] + $setting->value])->save();

    expect(Settings::get('fees.rate_percent'))->toBe(10);

    Setting::query()->findOrFail('limits')->delete();

    expect(Settings::get('limits.task_min'))->toBeNull();
});

it('bumps the shared version stamp when a setting is saved', function () {
    $before = Cache::get(Settings::VERSION_KEY);

    $setting = Setting::query()->findOrFail('fees');
    $setting->forceFill(['value' => ['min' => 11] + $setting->value])->save();

    expect(Cache::get(Settings::VERSION_KEY))->toBeString()->not->toBe($before);
});

it('reloads in a long-lived worker when another process bumped the version, once per job', function () {
    expect(Settings::get('fees.rate_percent'))->toBe(5);

    // Another process saved a setting: the row changed and the version moved.
    setFeeRaw('rate_percent', 10);
    Cache::forever(Settings::VERSION_KEY, 'other-process');

    expect(Settings::get('fees.rate_percent'))->toBe(5, 'the version is checked once per job, not per read');

    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn([]);
    event(new JobProcessing('sync', $job));

    expect(Settings::get('fees.rate_percent'))->toBe(10);

    setFeeRaw('rate_percent', 20);
    Settings::revalidate();

    expect(Settings::get('fees.rate_percent'))->toBe(10, 'an unchanged version keeps the cache');
});

it('refuses a fee setting that is negative or not an integer', function (string $name, mixed $value) {
    $current = Setting::query()->findOrFail('fees')->value;
    DB::table('settings')->where('key', 'fees')->update(['value' => json_encode([$name => $value] + $current)]);
    Settings::flush();

    expect(fn () => [W::fees()->taskFee(200), W::fees()->cashOutFee()])->toThrow(LogicException::class);
})->with([
    'negative rate' => ['rate_percent', -1],
    'negative min' => ['min', -10],
    'negative cash-out fee' => ['cash_out_fee', -15],
    'string min' => ['min', '10'],
    'float rate' => ['rate_percent', 5.5],
]);

it('refuses a fee rate above 100 percent', function () {
    setFee('rate_percent', 101);

    expect(fn () => W::fees()->taskFee(200))->toThrow(LogicException::class);

    setFee('rate_percent', 100);

    expect(W::fees()->taskFee(200))->toBe(200);
});

it('bumps the version only after the saving transaction commits', function () {
    $before = Cache::get(Settings::VERSION_KEY);

    DB::transaction(function () use ($before) {
        $setting = Setting::query()->findOrFail('fees');
        $setting->forceFill(['value' => ['min' => 12] + $setting->value])->save();

        expect(Cache::get(Settings::VERSION_KEY))->toBe($before, 'not visible before commit');
    });

    expect(Cache::get(Settings::VERSION_KEY))->toBeString()->not->toBe($before)
        ->and(W::fees()->taskFee(100))->toBe(12);
});

it('never bumps the version when the saving transaction rolls back', function () {
    Cache::forever(Settings::VERSION_KEY, 'stable');
    expect(Settings::get('fees.min'))->toBe(10);

    try {
        DB::transaction(function () {
            $setting = Setting::query()->findOrFail('fees');
            $setting->forceFill(['value' => ['min' => 12] + $setting->value])->save();

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    Settings::revalidate();

    expect(Cache::get(Settings::VERSION_KEY))->toBe('stable')
        ->and(Settings::get('fees.min'))->toBe(10);
});

it('reloads when the version stamp is missing from the cache store', function () {
    Cache::forever(Settings::VERSION_KEY, 'v1');
    expect(Settings::get('fees.rate_percent'))->toBe(5);

    setFeeRaw('rate_percent', 10);
    Cache::forget(Settings::VERSION_KEY);
    Settings::revalidate();

    expect(Settings::get('fees.rate_percent'))->toBe(10);
});

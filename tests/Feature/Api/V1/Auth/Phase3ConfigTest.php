<?php

use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Route;

it('seeds the OTP limits into the limits setting', function () {
    (new SettingSeeder)->run();
    Settings::flush();

    expect(Settings::get('limits.otp_per_phone_hour'))->toBe(3)
        ->and(Settings::get('limits.otp_per_device_hour'))->toBe(5)
        ->and(Settings::get('limits.otp_per_ip_hour'))->toBe(20)
        ->and(Settings::get('limits.otp_verify_per_phone_hour'))->toBe(10)
        ->and(Settings::get('limits.otp_verify_per_ip_hour'))->toBe(30);
});

it('keeps the existing limits keys when seeding the OTP limits', function () {
    (new SettingSeeder)->run();
    Settings::flush();

    expect(Settings::get('limits.max_open_tasks_per_user'))->toBe(5);
});

it('defines a private disk that is never public', function () {
    $disk = config('filesystems.disks.private');

    expect($disk)->toBeArray()
        ->and($disk)->not->toHaveKey('url')
        ->and($disk['visibility'] ?? 'private')->toBe('private')
        ->and($disk['root'] ?? '')->not->toContain('public');
});

it('names every Phase 3 API route under api.v1', function (string $name) {
    expect(Route::has($name))->toBeTrue();
})->with([
    'api.v1.auth.otp.request',
    'api.v1.auth.otp.verify',
    'api.v1.auth.token.destroy',
    'api.v1.me.show',
    'api.v1.me.update',
    'api.v1.me.photo.store',
    'api.v1.me.skills.update',
    'api.v1.me.devices.store',
    'api.v1.me.verification.store',
    'api.v1.me.verification.show',
    'api.v1.users.show',
]);

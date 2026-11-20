<?php

use App\Enums\DevicePlatform;
use App\Models\Device;
use App\Models\User;
use App\Services\DeviceService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
});

it('finds a public profile by an upper-case ulid', function () {
    $viewer = User::factory()->create();
    $user = User::factory()->create();

    $this->withToken(AuthFixtures::token($viewer))->getJson('/api/v1/users/'.strtoupper($user->ulid))
        ->assertOk()
        ->assertJsonPath('data.ulid', $user->ulid);
});

it('only routes users/{ulid} for a ulid', function (string $value) {
    $viewer = User::factory()->create();

    assertErrorShape($this->withToken(AuthFixtures::token($viewer))->getJson("/api/v1/users/{$value}"), 404, 'NOT_FOUND');
})->with(['not-a-ulid', '81JB3X5V8Y2K4M6N8P0Q2R4S6T', '01JB3X5V8Y2K4M6N8P0Q2R4S6']);

it('retries a device registration that lost a race on the same token', function () {
    $user = User::factory()->create();
    $rival = User::factory()->create();
    $raced = false;

    Device::creating(function (Device $device) use ($rival, &$raced) {
        if (! $raced) {
            $raced = true;
            DB::table('devices')->insert([
                'user_id' => $rival->id, 'fcm_token' => $device->fcm_token, 'platform' => 'android', 'last_seen_at' => now(),
            ]);
        }
    });

    $device = app(DeviceService::class)->register($user, 'raced-token:APA91x', DevicePlatform::Android, '1.0.0', null);

    expect($raced)->toBeTrue()
        ->and($device->user_id)->toBe($user->id)
        ->and(Device::query()->where('fcm_token', 'raced-token:APA91x')->sole()->user_id)->toBe($user->id);
});

it('turns off the Scribe docs routes in production, even when asked (decision 0010, Q6)', function (string $env, ?string $flag, bool $expected) {
    $saved = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null, getenv('APP_ENV')];
    $set = function (string $name, ?string $value): void {
        $value === null ? putenv($name) : putenv("{$name}={$value}");
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    };

    try {
        $set('APP_ENV', $env);
        $set('SCRIBE_ADD_ROUTES', $flag);
        $config = require config_path('scribe.php');
    } finally {
        $set('APP_ENV', $saved[2] === false ? null : $saved[2]);
        $set('SCRIBE_ADD_ROUTES', null);
    }

    expect($config['laravel']['add_routes'])->toBe($expected);
})->with([
    'production' => ['production', null, false],
    'production, opted in' => ['production', 'true', false],
    'local' => ['local', null, true],
]);

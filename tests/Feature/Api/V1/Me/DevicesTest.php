<?php

use App\Enums\UserStatus;
use App\Jobs\PruneIdleTokens;
use App\Models\Device;
use App\Models\User;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function registerDevice(User $user, array $body)
{
    return test()->withToken(AuthFixtures::token($user))->postJson('/api/v1/me/devices', $body);
}

function fcmToken(string $seed = 'a'): string
{
    return str_repeat($seed, 22).':APA91'.str_repeat($seed, 60);
}

it('registers a device with 201 and never echoes the fcm token', function () {
    $this->freezeSecond();
    $user = User::factory()->create();

    $response = registerDevice($user, ['fcm_token' => fcmToken(), 'platform' => 'android', 'app_version' => '1.0.3'])
        ->assertCreated();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(['platform', 'app_version', 'last_seen_at'])
        ->and($response->json('data.platform'))->toBe('android')
        ->and($response->json('data.app_version'))->toBe('1.0.3')
        ->and($response->json('data.last_seen_at'))->toMatch(AuthFixtures::ISO_Z)
        ->and($response->getContent())->not->toContain(fcmToken());

    $device = Device::query()->sole();
    expect($device->user_id)->toBe($user->id)
        ->and($device->fcm_token)->toBe(fcmToken())
        ->and($device->last_seen_at->equalTo(now()))->toBeTrue();
});

it('allows app_version to be left out', function () {
    registerDevice(User::factory()->create(), ['fcm_token' => fcmToken(), 'platform' => 'android'])
        ->assertCreated()
        ->assertJsonPath('data.app_version', null);
});

it('keeps one row when the same user registers the same token again', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    registerDevice($user, ['fcm_token' => fcmToken(), 'platform' => 'android', 'app_version' => '1.0.0'])->assertCreated();
    $this->travel(1)->hours();

    registerDevice($user, ['fcm_token' => fcmToken(), 'platform' => 'android', 'app_version' => '1.1.0'])->assertCreated();

    $device = Device::query()->sole();
    expect($device->app_version)->toBe('1.1.0')
        ->and($device->last_seen_at->equalTo(now()))->toBeTrue();
});

it('moves a token registered to another user to the new user', function () {
    $previous = User::factory()->create();
    Device::factory()->for($previous)->create(['fcm_token' => fcmToken()]);
    $user = User::factory()->create();

    registerDevice($user, ['fcm_token' => fcmToken(), 'platform' => 'android'])->assertCreated();

    expect(Device::query()->where('fcm_token', fcmToken())->sole()->user_id)->toBe($user->id)
        ->and($previous->devices()->count())->toBe(0);
});

it('keeps at most 5 devices, dropping the one seen least recently', function () {
    $user = User::factory()->create();
    $oldest = Device::factory()->for($user)->create(['last_seen_at' => now()->subDays(10)]);
    foreach (range(1, 4) as $i) {
        Device::factory()->for($user)->create(['last_seen_at' => now()->subDays($i)]);
    }

    registerDevice($user, ['fcm_token' => fcmToken('z'), 'platform' => 'android'])->assertCreated();

    expect($user->devices()->count())->toBe(5)
        ->and(Device::query()->whereKey($oldest->id)->exists())->toBeFalse()
        ->and($user->devices()->where('fcm_token', fcmToken('z'))->exists())->toBeTrue();
});

it('does not count other users devices toward the cap', function () {
    $user = User::factory()->create();
    Device::factory()->count(4)->for($user)->create();
    Device::factory()->count(5)->create();

    registerDevice($user, ['fcm_token' => fcmToken('z'), 'platform' => 'android'])->assertCreated();

    expect($user->devices()->count())->toBe(5)
        ->and(Device::query()->count())->toBe(10);
});

it('validates the device fields', function (array $body, string $field) {
    AuthFixtures::assertValidationError(registerDevice(User::factory()->create(), $body), $field);
})->with([
    'missing token' => [['platform' => 'android'], 'fcm_token'],
    'token too long' => [['fcm_token' => str_repeat('a', 256), 'platform' => 'android'], 'fcm_token'],
    'missing platform' => [['fcm_token' => 'abcdefgh:APA91xyz'], 'platform'],
    'ios not supported' => [['fcm_token' => 'abcdefgh:APA91xyz', 'platform' => 'ios'], 'platform'],
    'app_version too long' => [['fcm_token' => 'abcdefgh:APA91xyz', 'platform' => 'android', 'app_version' => str_repeat('9', 17)], 'app_version'],
]);

it('lets a suspended user register a device so they still get notices', function () {
    $user = User::factory()->create(['status' => UserStatus::Suspended]);

    registerDevice($user, ['fcm_token' => fcmToken(), 'platform' => 'android'])->assertCreated();
});

it('requires a token', function () {
    assertErrorShape($this->postJson('/api/v1/me/devices', ['fcm_token' => fcmToken(), 'platform' => 'android']), 401, 'UNAUTHENTICATED');
});

// --- Devices and sign-out ---------------------------------------------------------------

function signedInDevice(User $user, string $tokenName, string $seed): array
{
    $token = AuthFixtures::token($user, $tokenName);
    app('auth')->forgetGuards();
    test()->withToken($token)->postJson('/api/v1/me/devices', ['fcm_token' => fcmToken($seed), 'platform' => 'android'])->assertCreated();

    return [$token, Device::query()->where('fcm_token', fcmToken($seed))->sole()];
}

it('ties a registered device to the access token used', function () {
    $user = User::factory()->create();

    [, $device] = signedInDevice($user, 'phone', 'a');

    expect($device->personal_access_token_id)->toBe($user->tokens()->where('name', 'phone')->sole()->id);
});

it('removes the device registered with the token on sign-out, and only that one', function () {
    $user = User::factory()->create();
    [$phone] = signedInDevice($user, 'phone', 'a');
    signedInDevice($user, 'tablet', 'b');

    app('auth')->forgetGuards();
    $this->withToken($phone)->deleteJson('/api/v1/auth/token')->assertNoContent();

    expect($user->devices()->pluck('fcm_token')->all())->toBe([fcmToken('b')]);
});

it('removes every device of the user on revoke-all', function () {
    $user = User::factory()->create();
    [$phone] = signedInDevice($user, 'phone', 'a');
    signedInDevice($user, 'tablet', 'b');
    Device::factory()->for($user)->create();
    $other = Device::factory()->create();

    app('auth')->forgetGuards();
    $this->withToken($phone)->postJson('/api/v1/auth/tokens/revoke-all')->assertNoContent();

    expect($user->devices()->count())->toBe(0)
        ->and(Device::query()->pluck('id')->all())->toBe([$other->id]);
});

it('deletes the device with its token when the token is deleted otherwise', function () {
    $user = User::factory()->create();
    [, $device] = signedInDevice($user, 'phone', 'a');
    $untied = Device::factory()->for($user)->create(['personal_access_token_id' => null]);

    $user->tokens()->delete();

    expect(Device::query()->whereKey($device->id)->exists())->toBeFalse()
        ->and(Device::query()->whereKey($untied->id)->exists())->toBeTrue();
});

it('deletes the device of a token pruned as idle', function () {
    $user = User::factory()->create();
    [, $idle] = signedInDevice($user, 'idle-phone', 'a');
    [, $active] = signedInDevice($user, 'active-phone', 'b');
    // A query update: the model skips last_used_at writes under a minute old.
    $user->tokens()->where('name', 'idle-phone')->update(['last_used_at' => now()->subDays(91)]);

    (new PruneIdleTokens)->handle();

    expect(Device::query()->whereKey($idle->id)->exists())->toBeFalse()
        ->and(Device::query()->whereKey($active->id)->exists())->toBeTrue();
});

it('deletes the device of the token dropped by the 10-token cap on the 11th sign-in', function () {
    $user = User::factory()->create(['phone' => '+639171234567']);
    [, $oldest] = signedInDevice($user, 'oldest', 'a');
    // A query update: the model skips last_used_at writes under a minute old.
    $user->tokens()->where('name', 'oldest')->update(['last_used_at' => now()->subDays(30)]);
    foreach (range(2, 10) as $i) {
        $user->createToken("phone-{$i}")->accessToken->forceFill(['last_used_at' => now()->subDays(30 - $i)])->save();
    }

    $this->postJson(AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567'], ['X-Device-Id' => AuthFixtures::device()])->assertStatus(202);
    $this->postJson(AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => $this->otp->lastCodeFor('+639171234567')])->assertOk();

    expect($user->tokens()->count())->toBe(10)
        ->and($user->tokens()->where('name', 'oldest')->exists())->toBeFalse()
        ->and(Device::query()->whereKey($oldest->id)->exists())->toBeFalse();
});

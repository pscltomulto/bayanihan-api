<?php

use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\LedgerEntry;
use App\Models\OtpCode;
use App\Models\User;
use App\Models\UserStats;
use App\Models\Wallet;
use App\Services\FeeCalculator;
use App\Services\WalletService;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

/**
 * Request a code for the phone through the API and return the code the server sent.
 */
function sendCode(string $phone, string $device = 'device-000001'): string
{
    test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => $device])->assertStatus(202);

    return test()->otp->lastCodeFor($phone);
}

function verifyOtp(string $phone, string $code, array $extra = [], ?string $ip = null)
{
    if ($ip !== null) {
        test()->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    return test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => $code] + $extra);
}

/**
 * A six digit code different from the given one.
 */
function wrongCode(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

// --- Success ------------------------------------------------------------------------

it('signs a new phone in with a token, is_new true and the Me profile', function () {
    $code = sendCode('+639171234567');

    $response = verifyOtp('+639171234567', $code)->assertOk();

    expect($response->json('data'))->toHaveKeys(['token', 'is_new', 'user'])
        ->and(array_keys($response->json('data')))->toEqualCanonicalizing(['token', 'is_new', 'user'])
        ->and($response->json('data.is_new'))->toBeTrue()
        ->and($response->json('data.token'))->toStartWith('bayn_')
        ->and(array_keys($response->json('data.user')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS)
        ->and($response->json('data.user.phone'))->toBe('+639171234567')
        ->and($response->json('data.user.tier'))->toBe(0)
        ->and($response->json('data.user.status'))->toBe('active');
});

it('creates the new user at tier 0, active, with the phone verified', function () {
    $this->freezeSecond();
    $code = sendCode('+639171234567');

    verifyOtp('+639171234567', $code)->assertOk();

    $user = User::query()->where('phone', '+639171234567')->sole();
    expect($user->tier)->toBe(Tier::PhoneVerified)
        ->and($user->status)->toBe(UserStatus::Active)
        ->and($user->phone_verified_at?->equalTo(now()))->toBeTrue();
});

it('creates a zero wallet and a stats row for the new user, with no ledger rows', function () {
    $code = sendCode('+639171234567');

    verifyOtp('+639171234567', $code)->assertOk();

    $user = User::query()->where('phone', '+639171234567')->sole();
    $wallet = Wallet::query()->findOrFail($user->id);
    expect([$wallet->available, $wallet->locked, $wallet->pending_cash_out, $wallet->lifetime_earned, $wallet->lifetime_cash_in])
        ->each->toBe(0)
        ->and($wallet->cash_out_frozen)->toBeFalse()
        ->and(UserStats::query()->whereKey($user->id)->exists())->toBeTrue()
        ->and(LedgerEntry::query()->count())->toBe(0);
});

it('opens the new wallet through WalletService::openWallet', function () {
    $wallets = Mockery::mock(WalletService::class, [app(FeeCalculator::class)])->makePartial();
    $wallets->shouldReceive('openWallet')->once()->passthru();
    app()->instance(WalletService::class, $wallets);
    $code = sendCode('+639171234567');

    verifyOtp('+639171234567', $code)->assertOk();
});

it('creates nothing when opening the wallet fails during sign-up', function () {
    $wallets = Mockery::mock(WalletService::class, [app(FeeCalculator::class)])->makePartial();
    $wallets->shouldReceive('openWallet')->andThrow(new RuntimeException('wallet store down'));
    app()->instance(WalletService::class, $wallets);
    $code = sendCode('+639171234567');

    verifyOtp('+639171234567', $code)->assertStatus(500);

    expect(User::withTrashed()->where('phone', '+639171234567')->exists())->toBeFalse()
        ->and(UserStats::query()->count())->toBe(0)
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

it('signs an existing user in with is_new false and creates no duplicate rows', function () {
    $user = User::factory()->create(['phone' => '+639171234567']);
    [$users, $wallets, $stats] = [User::query()->count(), Wallet::query()->count(), UserStats::query()->count()];
    $code = sendCode('+639171234567');

    $response = verifyOtp('+639171234567', $code)->assertOk();

    expect($response->json('data.is_new'))->toBeFalse()
        ->and($response->json('data.user.ulid'))->toBe($user->ulid)
        ->and(User::query()->count())->toBe($users)
        ->and(Wallet::query()->count())->toBe($wallets)
        ->and(UserStats::query()->count())->toBe($stats);
});

it('accepts the phone in any supported format on verify', function () {
    $code = sendCode('+639171234567');

    verifyOtp('09171234567', $code)->assertOk();
});

it('names the token after device_name', function () {
    $code = sendCode('+639171234567');

    verifyOtp('+639171234567', $code, ['device_name' => 'Redmi Note 12'])->assertOk();

    expect(PersonalAccessToken::query()->sole()->name)->toBe('Redmi Note 12');
});

it('marks the code consumed after a successful sign-in', function () {
    $code = sendCode('+639171234567');

    verifyOtp('+639171234567', $code)->assertOk();

    expect(OtpCode::query()->sole()->consumed_at)->not->toBeNull();
});

it('signs a suspended user in', function () {
    User::factory()->create(['phone' => '+639171234567', 'status' => UserStatus::Suspended, 'suspended_reason' => 'Repeated no-shows']);
    $code = sendCode('+639171234567');

    $response = verifyOtp('+639171234567', $code)->assertOk();

    expect($response->json('data.user.status'))->toBe('suspended')
        ->and($response->json('data.user.suspended_reason'))->toBe('Repeated no-shows');
});

// --- Refusals -----------------------------------------------------------------------

it('refuses a closed account with 403 ACCOUNT_CLOSED', function () {
    User::factory()->create(['phone' => '+639171234567', 'status' => UserStatus::Closed]);
    AuthFixtures::issueCode('+639171234567', '123456');

    assertErrorShape(verifyOtp('+639171234567', '123456'), 403, 'ACCOUNT_CLOSED');
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('refuses the platform account with 403 ACCOUNT_CLOSED', function () {
    config(['bayanihan.platform_user_phone' => '+639170000001']);
    User::factory()->create(['phone' => '+639170000001', 'status' => UserStatus::Closed]);
    AuthFixtures::issueCode('+639170000001', '123456');

    assertErrorShape(verifyOtp('+639170000001', '123456'), 403, 'ACCOUNT_CLOSED');
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('refuses the platform account even if its status was set to active', function () {
    config(['bayanihan.platform_user_phone' => '+639170000001']);
    User::factory()->create(['phone' => '+639170000001', 'status' => UserStatus::Active]);
    AuthFixtures::issueCode('+639170000001', '123456');

    assertErrorShape(verifyOtp('+639170000001', '123456'), 403, 'ACCOUNT_CLOSED');
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('rejects a wrong code with OTP_INVALID and the attempts left', function () {
    $code = sendCode('+639171234567');

    $response = verifyOtp('+639171234567', wrongCode($code));

    assertErrorShape($response, 422, 'OTP_INVALID');
    expect($response->json('errors.attempts_left'))->toBe(4)
        ->and(OtpCode::query()->sole()->attempts)->toBe(1);
});

it('counts down attempts_left with each wrong code', function () {
    $code = sendCode('+639171234567');

    $left = collect(range(1, 5))->map(fn () => verifyOtp('+639171234567', wrongCode($code))->json('errors.attempts_left'))->all();

    expect($left)->toBe([4, 3, 2, 1, 0]);
});

it('locks the code after 5 wrong attempts, even for the right code', function () {
    $code = sendCode('+639171234567');
    foreach (range(1, 5) as $i) {
        verifyOtp('+639171234567', wrongCode($code))->assertStatus(422);
    }

    assertErrorShape(verifyOtp('+639171234567', $code), 429, 'OTP_LOCKED');
    expect(User::query()->where('phone', '+639171234567')->exists())->toBeFalse();
});

it('rejects an expired code with OTP_EXPIRED', function () {
    $code = sendCode('+639171234567');
    $this->travel(5 * 60 + 1)->seconds();

    assertErrorShape(verifyOtp('+639171234567', $code), 422, 'OTP_EXPIRED');
    expect(User::query()->where('phone', '+639171234567')->exists())->toBeFalse();
});

it('accepts a code just before it expires', function () {
    $code = sendCode('+639171234567');
    $this->travel(5 * 60 - 1)->seconds();

    verifyOtp('+639171234567', $code)->assertOk();
});

it('rejects a consumed code when it is used again', function () {
    $code = sendCode('+639171234567');
    verifyOtp('+639171234567', $code)->assertOk();

    assertErrorShape(verifyOtp('+639171234567', $code), 422, 'OTP_INVALID');
    expect(PersonalAccessToken::query()->count())->toBe(1);
});

it('accepts only the latest code once a new one was sent', function () {
    $first = sendCode('+639171234567');
    $this->travel(61)->seconds();
    $second = sendCode('+639171234567', AuthFixtures::device(2));
    expect($second)->not->toBe($first); // a collision is a 1 in a million flake; rerun if it ever happens

    assertErrorShape(verifyOtp('+639171234567', $first), 422, 'OTP_INVALID');
    verifyOtp('+639171234567', $second)->assertOk();
});

it('rejects a code for a phone that never requested one', function () {
    assertErrorShape(verifyOtp('+639171234567', '123456'), 422, 'OTP_INVALID');
});

it('validates the phone and the code', function (array $body, string $field) {
    AuthFixtures::assertValidationError($this->postJson(AuthFixtures::OTP_VERIFY, $body), $field);
})->with([
    'missing phone' => [['code' => '123456'], 'phone'],
    'invalid phone' => [['phone' => '0281234567', 'code' => '123456'], 'phone'],
    'missing code' => [['phone' => '+639171234567'], 'code'],
    'short code' => [['phone' => '+639171234567', 'code' => '12345'], 'code'],
    'letters in code' => [['phone' => '+639171234567', 'code' => '12a456'], 'code'],
]);

// --- Verify rate limits ------------------------------------------------------------------

it('allows 10 verify attempts per phone per hour and refuses the 11th even with the right code', function () {
    $code = sendCode('+639171234567', AuthFixtures::device(1));
    foreach (range(1, 5) as $i) {
        verifyOtp('+639171234567', wrongCode($code))->assertStatus(422);
    }
    $this->travel(61)->seconds();
    $code = sendCode('+639171234567', AuthFixtures::device(2));
    foreach (range(1, 5) as $i) {
        verifyOtp('+639171234567', wrongCode($code))->assertStatus(422);
    }
    $this->travel(61)->seconds();
    $code = sendCode('+639171234567', AuthFixtures::device(3));

    AuthFixtures::assertThrottled(verifyOtp('+639171234567', $code));
    expect(User::query()->where('phone', '+639171234567')->exists())->toBeFalse();
});

it('allows 30 verify attempts per ip per hour and refuses the 31st', function () {
    foreach (range(1, 30) as $i) {
        verifyOtp(AuthFixtures::phone($i), '123456', ip: '198.51.100.7')->assertStatus(422);
    }

    AuthFixtures::assertThrottled(verifyOtp(AuthFixtures::phone(31), '123456', ip: '198.51.100.7'));
});

it('allows verify attempts from an ip again after an hour', function () {
    foreach (range(1, 30) as $i) {
        verifyOtp(AuthFixtures::phone($i), '123456', ip: '198.51.100.7')->assertStatus(422);
    }

    $this->travel(61)->minutes();

    verifyOtp(AuthFixtures::phone(31), '123456', ip: '198.51.100.7')->assertStatus(422);
});

<?php

use App\Enums\UserStatus;
use App\Models\OtpCode;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function requestOtp(string $phone, string $device = 'device-000001', ?string $ip = null)
{
    $test = test();

    if ($ip !== null) {
        $test->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    return $test->postJson(AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => $device]);
}

// --- Response and storage -------------------------------------------------

it('accepts a code request with 202 and the expiry and resend timers', function () {
    requestOtp('+639171234567')
        ->assertStatus(202)
        ->assertExactJson(['data' => ['expires_in' => 300, 'resend_in' => 60]]);
});

it('sends a six digit code through the OtpSender', function () {
    requestOtp('+639171234567')->assertStatus(202);

    expect($this->otp->lastCodeFor('+639171234567'))->toMatch('/^\d{6}$/');
});

it('stores the code hashed, never in plain text', function () {
    requestOtp('+639171234567')->assertStatus(202);

    $code = $this->otp->lastCodeFor('+639171234567');
    $row = OtpCode::query()->where('phone', '+639171234567')->sole();

    expect($row->code_hash)->not->toBe($code)
        ->and($row->code_hash)->not->toContain($code)
        ->and(Hash::check($code, $row->code_hash))->toBeTrue();
});

it('stores the code with a five minute expiry, zero attempts and the client ip', function () {
    $this->freezeSecond();

    requestOtp('+639171234567', ip: '203.0.113.9')->assertStatus(202);

    $row = OtpCode::query()->where('phone', '+639171234567')->sole();
    expect($row->expires_at->equalTo(now()->addMinutes(5)))->toBeTrue()
        ->and($row->attempts)->toBe(0)
        ->and($row->consumed_at)->toBeNull()
        ->and($row->ip)->toBe('203.0.113.9');
});

it('returns the same body for unknown, existing, suspended, closed and platform phones', function () {
    config(['bayanihan.platform_user_phone' => '+639170000001']);
    User::factory()->create(['phone' => '+639170000002']);
    User::factory()->create(['phone' => '+639170000003', 'status' => UserStatus::Suspended]);
    User::factory()->create(['phone' => '+639170000004', 'status' => UserStatus::Closed]);
    User::factory()->create(['phone' => '+639170000001', 'status' => UserStatus::Closed]);

    $bodies = collect(['+639170000009', '+639170000002', '+639170000003', '+639170000004', '+639170000001'])
        ->map(fn (string $phone, int $i) => requestOtp($phone, AuthFixtures::device($i + 1))->assertStatus(202)->getContent())
        ->unique();

    expect($bodies)->toHaveCount(1)
        ->and(json_decode($bodies->first(), true))->toBe(['data' => ['expires_in' => 300, 'resend_in' => 60]]);
});

it('sends no code to a closed account', function () {
    User::factory()->create(['phone' => '+639170000004', 'status' => UserStatus::Closed]);

    requestOtp('+639170000004')->assertStatus(202);

    expect($this->otp->sent())->toBe([]);
});

it('sends no code to the platform account', function () {
    config(['bayanihan.platform_user_phone' => '+639170000001']);
    User::factory()->create(['phone' => '+639170000001', 'status' => UserStatus::Closed]);

    requestOtp('+639170000001')->assertStatus(202);

    expect($this->otp->sent())->toBe([]);
});

it('sends a code to a suspended account so it can sign in read-only', function () {
    User::factory()->create(['phone' => '+639170000003', 'status' => UserStatus::Suspended]);

    requestOtp('+639170000003')->assertStatus(202);

    expect($this->otp->lastCodeFor('+639170000003'))->toMatch('/^\d{6}$/');
});

// --- Phone normalisation ----------------------------------------------------

it('normalises the phone to E.164', function (string $input) {
    requestOtp($input)->assertStatus(202);

    expect(OtpCode::query()->sole()->phone)->toBe('+639171234567')
        ->and($this->otp->lastCodeFor('+639171234567'))->not->toBeNull();
})->with([
    'local 09' => '09171234567',
    'bare 9' => '9171234567',
    'country 63' => '639171234567',
    'e164' => '+639171234567',
]);

it('rejects a phone that is not a Philippine mobile number', function (string $input) {
    AuthFixtures::assertValidationError(requestOtp($input), 'phone');

    expect(OtpCode::query()->count())->toBe(0)
        ->and($this->otp->sent())->toBe([]);
})->with([
    'manila landline' => '0281234567',
    'too short' => '0917123',
    'too long' => '091712345678',
    'us number' => '+14155552671',
    'letters' => '0917abc4567',
    'empty' => '',
]);

it('requires a phone', function () {
    AuthFixtures::assertValidationError(
        $this->postJson(AuthFixtures::OTP_REQUEST, [], ['X-Device-Id' => AuthFixtures::device()]),
        'phone',
    );
});

// --- X-Device-Id --------------------------------------------------------------

it('requires the X-Device-Id header', function () {
    AuthFixtures::assertValidationError(
        $this->postJson(AuthFixtures::OTP_REQUEST, ['phone' => '+639171234567']),
        'device_id',
    );
});

it('rejects an X-Device-Id outside 8 to 100 characters', function (string $device) {
    AuthFixtures::assertValidationError(requestOtp('+639171234567', $device), 'device_id');
})->with([
    '7 chars' => str_repeat('a', 7),
    '101 chars' => str_repeat('a', 101),
]);

it('accepts an X-Device-Id of exactly 8 and 100 characters', function (string $device) {
    requestOtp('+639171234567', $device)->assertStatus(202);
})->with([
    '8 chars' => str_repeat('a', 8),
    '100 chars' => str_repeat('a', 100),
]);

// --- Resend cooldown ------------------------------------------------------------

it('refuses a second code for the same phone within 60 seconds', function () {
    requestOtp('+639171234567')->assertStatus(202);
    $this->travel(59)->seconds();

    AuthFixtures::assertThrottled(requestOtp('+639171234567'));
    expect($this->otp->sentTo('+639171234567'))->toHaveCount(1);
});

it('allows a resend after the 60 second cooldown', function () {
    requestOtp('+639171234567')->assertStatus(202);
    $this->travel(61)->seconds();

    requestOtp('+639171234567')->assertStatus(202);
    expect($this->otp->sentTo('+639171234567'))->toHaveCount(2);
});

it('applies the cooldown to the normalised phone whatever format is sent', function () {
    requestOtp('09171234567')->assertStatus(202);

    AuthFixtures::assertThrottled(requestOtp('+639171234567'));
});

// --- Hourly limits ------------------------------------------------------------------

it('allows 3 codes per phone per hour and refuses the 4th', function () {
    foreach (range(1, 3) as $i) {
        requestOtp('+639171234567', AuthFixtures::device($i))->assertStatus(202);
        $this->travel(61)->seconds();
    }

    AuthFixtures::assertThrottled(requestOtp('+639171234567', AuthFixtures::device(4)));
    expect($this->otp->sentTo('+639171234567'))->toHaveCount(3);
});

it('allows a phone again an hour after its limit was reached', function () {
    foreach (range(1, 3) as $i) {
        requestOtp('+639171234567', AuthFixtures::device($i))->assertStatus(202);
        $this->travel(61)->seconds();
    }

    $this->travel(61)->minutes();

    requestOtp('+639171234567', AuthFixtures::device(4))->assertStatus(202);
});

it('allows 5 codes per device per hour and refuses the 6th', function () {
    foreach (range(1, 5) as $i) {
        requestOtp(AuthFixtures::phone($i), 'shared-device-1')->assertStatus(202);
    }

    AuthFixtures::assertThrottled(requestOtp(AuthFixtures::phone(6), 'shared-device-1'));
    expect($this->otp->sentTo(AuthFixtures::phone(6)))->toBe([]);
});

it('allows a device again an hour after its limit was reached', function () {
    foreach (range(1, 5) as $i) {
        requestOtp(AuthFixtures::phone($i), 'shared-device-1')->assertStatus(202);
    }

    $this->travel(61)->minutes();

    requestOtp(AuthFixtures::phone(6), 'shared-device-1')->assertStatus(202);
});

it('allows 20 codes per ip per hour and refuses the 21st', function () {
    foreach (range(1, 20) as $i) {
        requestOtp(AuthFixtures::phone($i), AuthFixtures::device($i), '198.51.100.7')->assertStatus(202);
    }

    AuthFixtures::assertThrottled(requestOtp(AuthFixtures::phone(21), AuthFixtures::device(21), '198.51.100.7'));
    expect($this->otp->sentTo(AuthFixtures::phone(21)))->toBe([]);
});

it('counts the ip limit per ip', function () {
    foreach (range(1, 20) as $i) {
        requestOtp(AuthFixtures::phone($i), AuthFixtures::device($i), '198.51.100.7')->assertStatus(202);
    }

    requestOtp(AuthFixtures::phone(21), AuthFixtures::device(21), '198.51.100.8')->assertStatus(202);
});

it('allows an ip again an hour after its limit was reached', function () {
    foreach (range(1, 20) as $i) {
        requestOtp(AuthFixtures::phone($i), AuthFixtures::device($i), '198.51.100.7')->assertStatus(202);
    }

    $this->travel(61)->minutes();

    requestOtp(AuthFixtures::phone(21), AuthFixtures::device(21), '198.51.100.7')->assertStatus(202);
});

it('reads the per phone limit from the limits setting', function () {
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => ['otp_per_phone_hour' => 1] + $limits->value])->save();
    Settings::flush();

    requestOtp('+639171234567')->assertStatus(202);
    $this->travel(61)->seconds();

    AuthFixtures::assertThrottled(requestOtp('+639171234567', AuthFixtures::device(2)));
});

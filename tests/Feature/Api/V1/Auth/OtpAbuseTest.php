<?php

use App\Models\OtpCode;
use App\Models\Setting;
use App\Services\OtpService;
use App\Support\Settings;
use Illuminate\Support\Facades\Log;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function setLimits(array $values): void
{
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => $values + $limits->value])->save();
    Settings::flush();
}

function askCode(string $phone, string $device, string $ip = '127.0.0.1', array $headers = [])
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => $device] + $headers);
}

function tryCode(string $phone, string $code, string $ip = '127.0.0.1')
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => $code]);
}

// --- Global caps ------------------------------------------------------------------

it('refuses codes past the global hourly cap and logs one warning without phones or codes', function () {
    setLimits(['otp_global_hour' => 2]);
    Log::spy();

    askCode(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.1')->assertStatus(202);
    askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.2')->assertStatus(202);

    foreach (range(3, 5) as $i) {
        AuthFixtures::assertThrottled(askCode(AuthFixtures::phone($i), AuthFixtures::device($i), "198.51.100.{$i}"));
    }

    expect($this->otp->sent())->toHaveCount(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        $logged = json_encode($context);

        return $message === 'otp.global_cap_tripped'
            && $context['cap'] === 'hour'
            && ! str_contains($logged, '917');
    });
});

it('logs the cap again in the next window', function () {
    setLimits(['otp_global_hour' => 1]);
    Log::spy();

    askCode(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.1')->assertStatus(202);
    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.2'));
    $this->travel(61)->minutes();
    askCode(AuthFixtures::phone(3), AuthFixtures::device(3), '198.51.100.3')->assertStatus(202);
    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(4), AuthFixtures::device(4), '198.51.100.4'));

    Log::shouldHaveReceived('warning')->twice();
});

it('refuses codes past the global daily cap', function () {
    setLimits(['otp_global_day' => 1]);

    askCode(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.1')->assertStatus(202);
    $this->travel(2)->hours();

    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.2'));
});

it('seeds the global caps and the daily verify failure cap', function () {
    expect(Settings::get('limits.otp_global_hour'))->toBe(300)
        ->and(Settings::get('limits.otp_global_day'))->toBe(2000)
        ->and(Settings::get('limits.otp_verify_fail_per_phone_day'))->toBe(20);
});

// --- Refused requests --------------------------------------------------------------------
// Decision 0003 (fix round 2): a refused request keeps the hits it made on the
// limits it passed; only the limits after the one that refused it are untouched.

it('does not count requests refused by the cooldown toward the hourly phone limit', function () {
    foreach (range(1, 3) as $i) {
        askCode('+639171234567', AuthFixtures::device($i))->assertStatus(202);
        AuthFixtures::assertThrottled(askCode('+639171234567', AuthFixtures::device($i)));
        AuthFixtures::assertThrottled(askCode('+639171234567', AuthFixtures::device($i)));
        $this->travel(61)->seconds();
    }

    AuthFixtures::assertThrottled(askCode('+639171234567', AuthFixtures::device(4)));
    expect($this->otp->sentTo('+639171234567'))->toHaveCount(3);
});

it('counts a request refused by the device limit toward the phone limits it passed', function () {
    foreach (range(1, 5) as $i) {
        askCode(AuthFixtures::phone($i), 'shared-device-1')->assertStatus(202);
    }

    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(6), 'shared-device-1'));

    // The refused request started phone 6's 60 second cooldown.
    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(6), 'other-device-1'));
    $this->travel(61)->seconds();
    askCode(AuthFixtures::phone(6), 'other-device-1')->assertStatus(202);
});

it('counts a request refused by the ip limit toward the phone and device limits it passed', function () {
    setLimits(['otp_per_ip_hour' => 1, 'otp_per_device_hour' => 1]);
    askCode(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.7')->assertStatus(202);

    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.7'));

    $this->travel(61)->seconds();
    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.8'));
    $this->travel(61)->seconds();
    askCode(AuthFixtures::phone(2), AuthFixtures::device(3), '198.51.100.8')->assertStatus(202);
});

it('does not count a refused request toward the limits after the one that refused it', function () {
    setLimits(['otp_per_device_hour' => 1]);
    askCode(AuthFixtures::phone(1), 'shared-device-1', '198.51.100.7')->assertStatus(202);

    foreach (range(2, 25) as $i) {
        AuthFixtures::assertThrottled(askCode(AuthFixtures::phone($i), 'shared-device-1', '198.51.100.7'));
    }

    // 24 refusals stopped at the device limit, so the IP still has 19 of its 20 codes.
    askCode(AuthFixtures::phone(30), AuthFixtures::device(30), '198.51.100.7')->assertStatus(202);
});

// --- IP keys -------------------------------------------------------------------------------

it('buckets IPv6 addresses by their /64', function () {
    expect(OtpService::ipBucket('2001:db8:1:2::1'))->toBe(OtpService::ipBucket('2001:db8:1:2:ffff:ffff:ffff:ffff'))
        ->and(OtpService::ipBucket('2001:db8:1:2::1'))->toBe('2001:db8:1:2::/64')
        ->and(OtpService::ipBucket('2001:db8:1:3::1'))->not->toBe(OtpService::ipBucket('2001:db8:1:2::1'))
        ->and(OtpService::ipBucket('198.51.100.7'))->toBe('198.51.100.7');
});

it('buckets an IPv4-mapped IPv6 address as its IPv4 address', function () {
    expect(OtpService::ipBucket('::ffff:198.51.100.7'))->toBe('198.51.100.7')
        ->and(OtpService::ipBucket('::ffff:c633:6407'))->toBe('198.51.100.7')
        ->and(OtpService::ipBucket('::ffff:198.51.100.8'))->not->toBe(OtpService::ipBucket('::ffff:198.51.100.7'));
});

it('shares the per ip limit between an IPv4 address and its mapped form', function () {
    setLimits(['otp_per_ip_hour' => 1]);

    askCode(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.7')->assertStatus(202);

    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '::ffff:198.51.100.7'));
    askCode(AuthFixtures::phone(3), AuthFixtures::device(3), '::ffff:198.51.100.8')->assertStatus(202);
});

it('applies the per ip limit to a whole IPv6 /64', function () {
    foreach (range(1, 20) as $i) {
        askCode(AuthFixtures::phone($i), AuthFixtures::device($i), '2001:db8:1:2::'.dechex($i))->assertStatus(202);
    }

    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(21), AuthFixtures::device(21), '2001:db8:1:2:abcd::1'));
    askCode(AuthFixtures::phone(22), AuthFixtures::device(22), '2001:db8:1:3::1')->assertStatus(202);
});

it('ignores X-Forwarded-For from an untrusted peer', function () {
    setLimits(['otp_per_ip_hour' => 1]);

    askCode(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.7', ['X-Forwarded-For' => '203.0.113.1'])->assertStatus(202);
    AuthFixtures::assertThrottled(askCode(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.7', ['X-Forwarded-For' => '203.0.113.2']));

    expect(OtpCode::query()->sole()->ip)->toBe('198.51.100.7');
});

// --- Verify limits -------------------------------------------------------------------------

it('counts only failed verifies toward the per phone limit', function () {
    setLimits(['otp_verify_per_phone_hour' => 2]);
    AuthFixtures::issueCode('+639171234567', '111111');
    tryCode('+639171234567', '111111')->assertOk();

    AuthFixtures::issueCode('+639171234567', '222222');
    tryCode('+639171234567', '000000')->assertStatus(422);
    tryCode('+639171234567', '000000')->assertStatus(422);

    AuthFixtures::assertThrottled(tryCode('+639171234567', '222222'));
});

it('caps failed verifies per phone per day across hourly windows', function () {
    foreach (range(1, 2) as $window) {
        foreach (range(1, 2) as $code) {
            AuthFixtures::issueCode('+639171234567', '111111');
            foreach (range(1, 5) as $i) {
                tryCode('+639171234567', '000000', "198.51.100.{$window}")->assertStatus(422);
            }
        }
        $this->travel(61)->minutes();
    }

    AuthFixtures::issueCode('+639171234567', '111111');
    AuthFixtures::assertThrottled(tryCode('+639171234567', '111111', '198.51.100.3'));

    $this->travel(1)->days();
    AuthFixtures::issueCode('+639171234567', '111111');
    tryCode('+639171234567', '111111', '198.51.100.4')->assertOk();
});

it('does not count attempts without a live code toward the per phone limit', function () {
    setLimits(['otp_verify_per_phone_hour' => 1]);

    foreach (range(1, 3) as $i) {
        assertErrorShape(tryCode('+639171234567', '123456'), 422, 'OTP_INVALID');
    }

    AuthFixtures::issueCode('+639171234567', '111111');
    tryCode('+639171234567', '111111')->assertOk();
    foreach (range(1, 3) as $i) {
        assertErrorShape(tryCode('+639171234567', '111111'), 422, 'OTP_INVALID');
    }

    AuthFixtures::issueCode('+639171234567', '222222');
    $this->travel(301)->seconds();
    foreach (range(1, 3) as $i) {
        assertErrorShape(tryCode('+639171234567', '222222'), 422, 'OTP_EXPIRED');
    }

    AuthFixtures::issueCode('+639171234567', '333333');
    tryCode('+639171234567', '000000')->assertStatus(422);
    AuthFixtures::assertThrottled(tryCode('+639171234567', '333333'));
});

it('does not count attempts on a locked code toward the per phone limit', function () {
    AuthFixtures::issueCode('+639171234567', '111111');
    foreach (range(1, 5) as $i) {
        tryCode('+639171234567', '000000')->assertStatus(422);
    }
    foreach (range(1, 10) as $i) {
        assertErrorShape(tryCode('+639171234567', '111111', "198.51.100.{$i}"), 429, 'OTP_LOCKED');
    }

    AuthFixtures::issueCode('+639171234567', '222222');
    foreach (range(1, 5) as $i) {
        tryCode('+639171234567', '000000', '198.51.100.20')->assertStatus(422);
    }
    AuthFixtures::assertThrottled(tryCode('+639171234567', '222222', '198.51.100.20'));
});

it('still counts attempts without a live code toward the per ip limit', function () {
    setLimits(['otp_verify_per_ip_hour' => 3]);

    foreach (range(1, 3) as $i) {
        tryCode(AuthFixtures::phone($i), '123456', '198.51.100.7')->assertStatus(422);
    }

    AuthFixtures::assertThrottled(tryCode(AuthFixtures::phone(4), '123456', '198.51.100.7'));
});

it('counts every verify, successful or not, toward the per ip limit', function () {
    setLimits(['otp_verify_per_ip_hour' => 2]);
    AuthFixtures::issueCode(AuthFixtures::phone(1), '111111');
    AuthFixtures::issueCode(AuthFixtures::phone(2), '222222');

    tryCode(AuthFixtures::phone(1), '111111', '198.51.100.7')->assertOk();
    tryCode(AuthFixtures::phone(2), '222222', '198.51.100.7')->assertOk();

    AuthFixtures::assertThrottled(tryCode(AuthFixtures::phone(3), '123456', '198.51.100.7'));
});

// --- Error details ----------------------------------------------------------------------------

it('sends no attempts_left when the phone has no code', function () {
    $response = tryCode('+639171234567', '123456');

    assertErrorShape($response, 422, 'OTP_INVALID');
    expect($response->getContent())->toContain('"errors":{}');
});

it('sends no attempts_left for a code that was already used', function () {
    AuthFixtures::issueCode('+639171234567', '111111');
    tryCode('+639171234567', '111111')->assertOk();

    $response = tryCode('+639171234567', '111111');

    assertErrorShape($response, 422, 'OTP_INVALID');
    expect($response->getContent())->toContain('"errors":{}');
});

it('tells a locked code when it can try again: the time left on the code', function () {
    $this->freezeSecond();
    AuthFixtures::issueCode('+639171234567', '111111');
    foreach (range(1, 5) as $i) {
        tryCode('+639171234567', '000000')->assertStatus(422);
    }
    $this->travel(100)->seconds();

    $response = tryCode('+639171234567', '111111');

    assertErrorShape($response, 429, 'OTP_LOCKED');
    expect($response->headers->get('Retry-After'))->toBe('200');
});

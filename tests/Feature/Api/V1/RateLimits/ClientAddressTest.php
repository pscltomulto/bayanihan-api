<?php

use App\Models\Setting;
use App\Providers\AppServiceProvider;
use App\Support\Settings;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthFixtures;

/*
| Run I1 task 7 (api-gaps P3): limits keyed by address work behind the
| proxy and behind carrier NAT.
|
| Contract (owner Q4 A):
| - health: 300 a minute, keyed by the address group (OtpService::ipBucket:
|   IPv4 as is, IPv6 by /64). A loosening from 60, on purpose.
| - Behind a trusted proxy (TRUSTED_PROXIES) limits key by the client in
|   X-Forwarded-For; from an untrusted peer that header is ignored.
| - OTP per-IP defaults unchanged (20 codes, 30 verifies an hour); tripping
|   either logs otp.ip_cap_tripped once per bucket per hour, with the bucket
|   hashed (no raw address in the log).
*/

beforeEach(function () {
    AuthFixtures::boot();
});

afterEach(function () {
    TrustProxies::flushState();
});

function trustProxy(string $proxy): void
{
    config(['bayanihan.trusted_proxies' => [$proxy]]);
    (new AppServiceProvider(app()))->boot();
}

/**
 * @param  array<string, string>  $headers
 */
function healthFrom(string $peer, array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $peer])->getJson('/api/v1/health', $headers);
}

/**
 * @param  array<string, string>  $headers
 */
function codeFrom(int $n, string $peer, array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $peer])
        ->postJson(AuthFixtures::OTP_REQUEST, ['phone' => AuthFixtures::phone($n)], ['X-Device-Id' => AuthFixtures::device($n)] + $headers);
}

function addressLimits(array $values): void
{
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => $values + $limits->value])->save();
    Settings::flush();
}

/**
 * Collect every log line written from now on (any level).
 */
function captureLogs(): ArrayObject
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, fn (MessageLogged $event) => $logged->append($event));

    return $logged;
}

/**
 * @return list<MessageLogged>
 */
function ipCapTrips(ArrayObject $logged): array
{
    return array_values(array_filter($logged->getArrayCopy(), fn (MessageLogged $e) => $e->message === 'otp.ip_cap_tripped'));
}

// --- health ----------------------------------------------------------------------------------

it('registers health at 300 a minute keyed by the address group', function () {
    $resolver = RateLimiter::limiter('health');
    $limitFor = fn (string $ip) => array_values(is_array($r = $resolver(Request::create('/', server: ['REMOTE_ADDR' => $ip]))) ? $r : [$r])[0];

    expect([$limitFor('203.0.113.7')->maxAttempts, $limitFor('203.0.113.7')->decaySeconds])->toBe([300, 60])
        ->and($limitFor('203.0.113.7')->key)->not->toBe($limitFor('203.0.113.8')->key)
        ->and($limitFor('2001:db8:1:2::1')->key)->toBe($limitFor('2001:db8:1:2:ffff::9')->key)
        ->and($limitFor('2001:db8:1:2::1')->key)->not->toBe($limitFor('2001:db8:1:3::1')->key);
});

it('answers 300 health checks a minute from one address, then 429', function () {
    foreach (range(1, 300) as $i) {
        healthFrom('203.0.113.7')->assertOk();
    }

    AuthFixtures::assertThrottled(healthFrom('203.0.113.7'));
    healthFrom('203.0.113.8')->assertOk();
});

it('shares one health budget across an IPv6 /64 and not with the next /64', function () {
    foreach (range(1, 300) as $i) {
        healthFrom('2001:db8:1:2::'.dechex($i))->assertOk();
    }

    AuthFixtures::assertThrottled(healthFrom('2001:db8:1:2:abcd::1'));
    healthFrom('2001:db8:1:3::1')->assertOk();
});

// --- Behind the proxy ------------------------------------------------------------------------

it('gives two clients behind the trusted proxy separate health budgets', function () {
    trustProxy('10.0.0.1');

    foreach (range(1, 300) as $i) {
        healthFrom('10.0.0.1', ['X-Forwarded-For' => '203.0.113.7'])->assertOk();
    }

    AuthFixtures::assertThrottled(healthFrom('10.0.0.1', ['X-Forwarded-For' => '203.0.113.7']));
    healthFrom('10.0.0.1', ['X-Forwarded-For' => '203.0.113.8'])->assertOk();
});

it('gives two clients behind the trusted proxy separate OTP per IP budgets', function () {
    trustProxy('10.0.0.1');
    addressLimits(['otp_per_ip_hour' => 1]);

    codeFrom(1, '10.0.0.1', ['X-Forwarded-For' => '203.0.113.7'])->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(2, '10.0.0.1', ['X-Forwarded-For' => '203.0.113.7']));
    codeFrom(3, '10.0.0.1', ['X-Forwarded-For' => '203.0.113.8'])->assertStatus(202);
});

it('ignores X-Forwarded-For from an untrusted peer, so spoofing does not reset the health budget', function () {
    trustProxy('10.0.0.1');

    foreach (range(1, 300) as $i) {
        healthFrom('198.51.100.7', ['X-Forwarded-For' => '203.0.113.'.($i % 250 + 1)])->assertOk();
    }

    AuthFixtures::assertThrottled(healthFrom('198.51.100.7', ['X-Forwarded-For' => '192.0.2.1']));
});

it('ignores X-Forwarded-For from an untrusted peer on the OTP per IP budget', function () {
    trustProxy('10.0.0.1');
    addressLimits(['otp_per_ip_hour' => 1]);

    codeFrom(1, '198.51.100.7', ['X-Forwarded-For' => '203.0.113.1'])->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(2, '198.51.100.7', ['X-Forwarded-For' => '203.0.113.2']));
});

// --- OTP per-IP defaults and the trip log ---------------------------------------------------------

it('keeps the OTP per IP defaults at 20 codes and 30 verifies an hour', function () {
    expect(Settings::get('limits.otp_per_ip_hour'))->toBe(20)
        ->and(Settings::get('limits.otp_verify_per_ip_hour'))->toBe(30)
        ->and(Settings::get('limits.otp_per_phone_hour'))->toBe(3)
        ->and(Settings::get('limits.otp_per_device_hour'))->toBe(5)
        ->and(Settings::get('limits.otp_global_hour'))->toBe(300);
});

it('logs otp.ip_cap_tripped once when the per IP code limit trips, without the address', function () {
    addressLimits(['otp_per_ip_hour' => 1]);
    $logged = captureLogs();

    codeFrom(1, '203.0.113.7')->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(2, '203.0.113.7'));
    AuthFixtures::assertThrottled(codeFrom(3, '203.0.113.7'));

    $trips = ipCapTrips($logged);
    expect($trips)->toHaveCount(1)
        ->and($trips[0]->context)->not->toBe([])
        ->and(json_encode($trips[0]->context))->not->toContain('203.0.113.7')
        ->and(json_encode($trips[0]->context))->not->toContain('203.0.113');
});

it('logs otp.ip_cap_tripped once when the per IP verify limit trips, without the address', function () {
    addressLimits(['otp_verify_per_ip_hour' => 1]);
    $logged = captureLogs();

    test()->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::7'])
        ->postJson(AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '000000'])->assertStatus(422);
    AuthFixtures::assertThrottled(test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '000000']));
    AuthFixtures::assertThrottled(test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '000000']));

    $trips = ipCapTrips($logged);
    expect($trips)->toHaveCount(1)
        ->and(json_encode($trips[0]->context))->not->toContain('2001:db8')
        ->and(json_encode($trips[0]->context))->not->toContain('2001:0db8');
});

it('logs otp.ip_cap_tripped separately for each address group and again the next hour', function () {
    addressLimits(['otp_per_ip_hour' => 1]);
    $logged = captureLogs();

    codeFrom(1, '203.0.113.7')->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(2, '203.0.113.7'));
    codeFrom(3, '203.0.113.8')->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(4, '203.0.113.8'));
    $this->travel(61)->minutes();
    codeFrom(5, '203.0.113.7')->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(6, '203.0.113.7'));

    $trips = ipCapTrips($logged);
    expect($trips)->toHaveCount(3)
        ->and(json_encode($trips[0]->context))->not->toBe(json_encode($trips[1]->context));
});

it('logs no otp.ip_cap_tripped when a per phone limit refuses', function () {
    $logged = captureLogs();

    codeFrom(1, '203.0.113.7')->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(1, '203.0.113.7'));

    expect(ipCapTrips($logged))->toBe([]);
});

it('keys the trip log\'s address group with a purpose key, not APP_KEY itself', function () {
    addressLimits(['otp_per_ip_hour' => 1]);
    $logged = captureLogs();

    codeFrom(1, '203.0.113.7')->assertStatus(202);
    AuthFixtures::assertThrottled(codeFrom(2, '203.0.113.7'));

    $group = ipCapTrips($logged)[0]->context['group'] ?? null;
    expect($group)->toBeString()
        ->and($group)->not->toBe(substr(hash_hmac('sha256', 'otp:ip:203.0.113.7', (string) config('app.key')), 0, 16));
});

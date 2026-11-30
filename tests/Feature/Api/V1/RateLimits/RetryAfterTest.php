<?php

use App\Models\Setting;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthFixtures;
use Tests\Support\Browser;
use Tests\Support\ExhaustedRateLimiter;
use Tests\Support\ImageFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Run I1 task 6 (api-gaps P2): one 429 contract a script can read.
|
| Contract:
| - Every 429 on /api has a Retry-After header, a positive integer of
|   seconds, and errors.retry_after equal to it (same number, one source).
| - Covered: every named limiter on an /api route (the route sweep fails
|   when a new throttled route answers otherwise), the OTP caps in
|   OtpService and OTP_LOCKED.
| - A 429 to the app origin carries the CORS headers, with Retry-After exposed.
| - Chat 429s also carry errors.limit: chat_text (31st text in a minute) or
|   chat_photo (21st photo in an hour), owner Q5; code and message unchanged.
| - Errors other than 429 have no retry_after.
*/

beforeEach(function () {
    $this->otp = AuthFixtures::boot();
});

function retryLimits(array $values): void
{
    $limits = Setting::query()->findOrFail('limits');
    $limits->forceFill(['value' => $values + $limits->value])->save();
    Settings::flush();
}

function assertRetryContract(TestResponse $response, string $code = 'TOO_MANY_REQUESTS', string $label = ''): void
{
    assertErrorShape($response, 429, $code);

    $header = $response->headers->get('Retry-After');
    expect($header)->not->toBeNull("{$label}: no Retry-After header")
        ->and((string) $header)->toMatch('/^[1-9][0-9]*$/', "{$label}: Retry-After is not a positive integer")
        ->and($response->json('errors.retry_after'))->toBe((int) $header, "{$label}: errors.retry_after differs from Retry-After");
}

function otpAsk(string $phone, string $device, string $ip = '127.0.0.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(AuthFixtures::OTP_REQUEST, ['phone' => $phone], ['X-Device-Id' => $device]);
}

function otpTry(string $phone, string $code, string $ip = '127.0.0.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(AuthFixtures::OTP_VERIFY, ['phone' => $phone, 'code' => $code]);
}

/**
 * A URI for the route with a valid-looking value for every parameter (a ULID,
 * the first allowed value or 1), signed when the route needs a signature.
 */
function sweepUri(LaravelRoute $route): string
{
    $parameters = [];

    foreach ($route->parameterNames() as $name) {
        $where = $route->wheres[$name] ?? null;
        $parameters[$name] = match (true) {
            $where === '[0-9]+' => '1',
            is_string($where) && str_contains($where, '|') => explode('|', $where)[0],
            default => (string) Str::ulid(),
        };
    }

    if ($route->getName() === null) {
        $uri = '/'.$route->uri();

        foreach ($parameters as $name => $value) {
            $uri = str_replace('{'.$name.'}', $value, $uri);
        }

        return $uri;
    }

    return in_array('signed', $route->gatherMiddleware(), true)
        ? URL::temporarySignedRoute($route->getName(), now()->addMinutes(5), $parameters, absolute: false)
        : route($route->getName(), $parameters, absolute: false);
}

// --- Every throttled /api route ---------------------------------------------------------------

it('answers every throttled /api route\'s 429 with Retry-After and an equal errors.retry_after', function () {
    W::boot();
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'test-key', 'secret' => 'test-secret', 'app_id' => '1001',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
            'client_options' => [],
        ],
    ]);
    Broadcast::forgetDrivers();
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    ExhaustedRateLimiter::install();

    $routes = array_filter(app('router')->getRoutes()->getRoutes(), function (LaravelRoute $route) {
        return str_starts_with($route->uri(), 'api/')
            && array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')) !== [];
    });
    expect(count($routes))->toBeGreaterThan(40);

    $failures = [];

    foreach ($routes as $route) {
        $method = $route->methods()[0];
        $label = $method.' '.$route->uri();
        app('auth')->forgetGuards();
        $response = test()->withToken($token)->json($method, sweepUri($route));

        if ($response->getStatusCode() !== 429) {
            $failures[] = "{$label}: answered {$response->getStatusCode()}, not 429";

            continue;
        }

        $header = $response->headers->get('Retry-After');

        if (! is_string($header) || ! preg_match('/^[1-9][0-9]*$/', $header)) {
            $failures[] = "{$label}: Retry-After [".var_export($header, true).'] is not a positive integer';
        } elseif ($response->json('errors.retry_after') !== (int) $header) {
            $failures[] = "{$label}: errors.retry_after [".var_export($response->json('errors.retry_after'), true)."] differs from Retry-After [{$header}]";
        }
    }

    expect($failures)->toBe([]);
});

// --- OTP caps ---------------------------------------------------------------------------------------

it('gives the OTP resend cooldown 429 both retry times', function () {
    otpAsk('+639171234567', AuthFixtures::device(1))->assertStatus(202);

    assertRetryContract(otpAsk('+639171234567', AuthFixtures::device(1)), label: 'resend');
});

it('gives the OTP per phone 429 both retry times', function () {
    foreach (range(1, 3) as $i) {
        otpAsk('+639171234567', AuthFixtures::device($i))->assertStatus(202);
        $this->travel(61)->seconds();
    }

    assertRetryContract(otpAsk('+639171234567', AuthFixtures::device(4)), label: 'phone');
});

it('gives the OTP per device 429 both retry times', function () {
    foreach (range(1, 5) as $i) {
        otpAsk(AuthFixtures::phone($i), AuthFixtures::device(1))->assertStatus(202);
    }

    assertRetryContract(otpAsk(AuthFixtures::phone(6), AuthFixtures::device(1)), label: 'device');
});

it('gives the OTP per IP 429 both retry times', function () {
    retryLimits(['otp_per_ip_hour' => 1]);
    otpAsk(AuthFixtures::phone(1), AuthFixtures::device(1))->assertStatus(202);

    assertRetryContract(otpAsk(AuthFixtures::phone(2), AuthFixtures::device(2)), label: 'ip');
});

it('gives the OTP global cap 429 both retry times', function () {
    retryLimits(['otp_global_hour' => 1]);
    otpAsk(AuthFixtures::phone(1), AuthFixtures::device(1), '198.51.100.1')->assertStatus(202);

    assertRetryContract(otpAsk(AuthFixtures::phone(2), AuthFixtures::device(2), '198.51.100.2'), label: 'global');
});

it('gives the OTP verify per IP 429 both retry times', function () {
    retryLimits(['otp_verify_per_ip_hour' => 1]);
    otpTry('+639171234567', '000000')->assertStatus(422);

    assertRetryContract(otpTry('+639171234567', '000000'), label: 'verify ip');
});

it('gives the OTP verify per phone 429 both retry times', function () {
    retryLimits(['otp_verify_per_phone_hour' => 1]);
    AuthFixtures::issueCode('+639171234567', '123456');
    otpTry('+639171234567', '000000')->assertStatus(422);

    assertRetryContract(otpTry('+639171234567', '000000'), label: 'verify phone');
});

it('gives OTP_LOCKED both retry times', function () {
    AuthFixtures::issueCode('+639171234567', '123456');

    foreach (range(1, 5) as $i) {
        otpTry('+639171234567', '000000')->assertStatus(422);
    }

    assertRetryContract(otpTry('+639171234567', '123456'), 'OTP_LOCKED', 'locked');
});

// --- CORS on a 429 -----------------------------------------------------------------------------------

it('sends a 429 to the app origin with the CORS headers and Retry-After exposed', function () {
    ExhaustedRateLimiter::install();
    $limited = test()->getJson('/api/v1/health', ['Origin' => Browser::APP_ORIGIN]);

    assertRetryContract($limited, label: 'health from the app origin');
    expect($limited->headers->get('Access-Control-Allow-Origin'))->toBe(Browser::APP_ORIGIN)
        ->and($limited->headers->get('Access-Control-Allow-Credentials'))->toBe('true')
        ->and(strtolower((string) $limited->headers->get('Access-Control-Expose-Headers')))->toContain('retry-after');
});

// --- Chat ---------------------------------------------------------------------------------------------

it('names chat_text on the 31st chat text in a minute', function () {
    W::boot('tasks.messages.store');
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 30) as $i) {
        W::say($worker, $task, "Papunta na po {$i}")->assertCreated();
    }

    $response = W::say($worker, $task, 'Papunta na po 31');

    assertRetryContract($response, label: 'chat text');
    expect($response->json('message'))->toBe('Too many requests.')
        ->and($response->json('errors.limit'))->toBe('chat_text')
        ->and(array_keys($response->json('errors')))->toEqualCanonicalizing(['retry_after', 'limit']);
});

it('names chat_photo on the 21st chat photo in an hour', function () {
    W::boot('tasks.messages.store');
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);

    foreach (range(1, 20) as $i) {
        W::send($worker, $task, ['image' => ImageFixtures::fakeJpeg(32, 24)])->assertCreated();
    }

    $response = W::send($worker, $task, ['image' => ImageFixtures::fakeJpeg(32, 24)]);

    assertRetryContract($response, label: 'chat photo');
    expect($response->json('message'))->toBe('Too many requests.')
        ->and($response->json('errors.limit'))->toBe('chat_photo')
        ->and(array_keys($response->json('errors')))->toEqualCanonicalizing(['retry_after', 'limit']);
});

// --- Not on other errors ------------------------------------------------------------------------------

it('puts no retry_after on errors other than 429 (:dataset)', function (Closure $call, int $status) {
    $response = $call();

    $response->assertStatus($status);
    expect((array) $response->json('errors'))->not->toHaveKey('retry_after')
        ->and($response->headers->has('Retry-After'))->toBeFalse();
})->with([
    '401' => [fn () => test()->getJson('/api/v1/me'), 401],
    '404' => [fn () => test()->getJson('/api/v1/no-such-route'), 404],
    '422 validation' => [fn () => test()->postJson(AuthFixtures::OTP_REQUEST, ['phone' => 'nope'], ['X-Device-Id' => AuthFixtures::device()]), 422],
    '422 OTP_INVALID' => [fn () => test()->postJson(AuthFixtures::OTP_VERIFY, ['phone' => '+639171234567', 'code' => '000000']), 422],
]);

it('answers a locked code that has since expired with OTP_EXPIRED, not a 1-second OTP_LOCKED', function () {
    AuthFixtures::issueCode('+639171234567', '123456');

    foreach (range(1, 5) as $i) {
        otpTry('+639171234567', '000000')->assertStatus(422);
    }

    $this->travel(6)->minutes();
    $response = otpTry('+639171234567', '123456');

    assertErrorShape($response, 422, 'OTP_EXPIRED');
    expect($response->headers->has('Retry-After'))->toBeFalse();
});

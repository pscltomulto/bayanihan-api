<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;

/*
| Run I1 task 1: one env var, FRONTEND_URLS, drives every origin list.
|
| Contract:
| - The local default (phpunit and .env.example) is
|   http://app.bayanihan.test,http://localhost:5173 (owner Q6).
| - CORS on api/*: exact allowed origins, credentials allowed, never `*`;
|   methods GET POST PUT PATCH DELETE OPTIONS; the request headers the PWA
|   sends are allowed; Retry-After and X-RateLimit-Limit/Remaining exposed.
| - sanctum.stateful lists the frontend host[:port]s and not the APP_URL host,
|   so /docs "try it" stays a token client.
| - Sanctum's own /sanctum/csrf-cookie route is off (owner Q2).
| - Reverb's allowed origins default to the frontend hosts when
|   REVERB_ALLOWED_ORIGINS is unset.
*/

/**
 * @param  array<string, string>  $headers
 */
function preflight(string $origin, string $uri = '/api/v1/auth/otp/request', array $headers = []): TestResponse
{
    $server = ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('OPTIONS', $uri, [], [], [], $server);
}

/**
 * @return list<string> a comma-separated header value, lower-cased and trimmed
 */
function headerList(TestResponse $response, string $name): array
{
    return array_values(array_filter(array_map(fn (string $v) => strtolower(trim($v)), explode(',', (string) $response->headers->get($name)))));
}

/**
 * Evaluate a config file again with the given environment variables set.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function configWithEnv(string $file, array $env): array
{
    $saved = [];

    foreach ($env as $key => $value) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return require config_path($file);
    } finally {
        foreach ($saved as $key => [$envValue, $serverValue, $putValue]) {
            if ($envValue === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $envValue;
            }

            if ($serverValue === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $serverValue;
            }

            putenv($putValue === false ? $key : "{$key}={$putValue}");
        }
    }
}

// --- CORS ------------------------------------------------------------------------------

it('answers a preflight from the app origin with that origin, credentials and the requested headers', function () {
    $response = preflight(Browser::APP_ORIGIN, headers: ['Access-Control-Request-Headers' => 'x-csrf-token,x-device-id,content-type']);

    $response->assertStatus(204);
    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe(Browser::APP_ORIGIN)
        ->and($response->headers->get('Access-Control-Allow-Credentials'))->toBe('true');

    $allowed = headerList($response, 'Access-Control-Allow-Headers');
    foreach (['x-csrf-token', 'x-device-id', 'content-type'] as $header) {
        expect($allowed)->toContain($header);
    }
});

it('allows every header the PWA sends on a preflight', function () {
    $headers = 'accept,content-type,x-requested-with,x-csrf-token,x-device-id,idempotency-key,x-socket-id';

    $response = preflight(Browser::APP_ORIGIN, headers: ['Access-Control-Request-Headers' => $headers]);

    $response->assertStatus(204);
    $allowed = headerList($response, 'Access-Control-Allow-Headers');
    foreach (explode(',', $headers) as $header) {
        expect($allowed)->toContain($header);
    }
});

it('allows the methods GET POST PUT PATCH DELETE OPTIONS on a preflight', function () {
    $response = preflight(Browser::APP_ORIGIN, headers: ['Access-Control-Request-Method' => 'DELETE']);

    $response->assertStatus(204);
    expect(headerList($response, 'Access-Control-Allow-Methods'))
        ->toEqualCanonicalizing(['get', 'post', 'put', 'patch', 'delete', 'options']);
});

it('answers a preflight from the Vite dev origin', function () {
    $response = preflight(Browser::VITE_ORIGIN, headers: ['Access-Control-Request-Headers' => 'x-csrf-token']);

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe(Browser::VITE_ORIGIN);
});

it('caches a preflight for 600 seconds', function () {
    expect(preflight(Browser::APP_ORIGIN)->headers->get('Access-Control-Max-Age'))->toBe('600');
});

it('gives a preflight from another origin no Access-Control-Allow-Origin (:dataset)', function (string $origin) {
    $response = preflight($origin, headers: ['Access-Control-Request-Headers' => 'x-csrf-token,x-device-id,content-type']);

    expect($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
})->with([
    'another site' => ['https://evil.example'],
    'a look-alike subdomain' => ['http://app.bayanihan.test.evil.example'],
    'the app host over another scheme' => ['https://app.bayanihan.test'],
    'the app host on another port' => ['http://app.bayanihan.test:8080'],
]);

it('exposes Retry-After and the rate-limit headers on an actual request from the app origin', function () {
    $response = test()->getJson('/api/v1/health', ['Origin' => Browser::APP_ORIGIN])->assertOk();

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe(Browser::APP_ORIGIN)
        ->and($response->headers->get('Access-Control-Allow-Credentials'))->toBe('true')
        ->and(headerList($response, 'Access-Control-Expose-Headers'))->toContain('retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining');
});

it('never answers Access-Control-Allow-Origin * on the API', function () {
    $response = test()->getJson('/api/v1/health', ['Origin' => 'https://evil.example'])->assertOk();

    expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('*')
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

it('derives the CORS origins exactly from FRONTEND_URLS', function () {
    expect(config('cors.paths'))->toBe(['api/*'])
        ->and(config('cors.allowed_origins'))->toEqualCanonicalizing([Browser::APP_ORIGIN, Browser::VITE_ORIGIN])
        ->and(config('cors.allowed_origins_patterns'))->toBe([])
        ->and(config('cors.supports_credentials'))->toBeTrue();
});

// --- Sanctum ---------------------------------------------------------------------------------

it('lists the frontend hosts as stateful and not the API host', function () {
    $apiHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    $apiHostWithPort = $apiHost.(($port = parse_url((string) config('app.url'), PHP_URL_PORT)) ? ':'.$port : '');
    $stateful = config('sanctum.stateful');

    expect($stateful)->toBeArray()->toContain('app.bayanihan.test', 'localhost:5173')
        ->and($stateful)->not->toContain($apiHost)
        ->and($stateful)->not->toContain($apiHostWithPort)
        ->and($stateful)->not->toContain('127.0.0.1')
        ->and($stateful)->not->toContain('127.0.0.1:8000');
});

it('switches Sanctum\'s own csrf-cookie route off', function () {
    expect(Route::has('sanctum.csrf-cookie'))->toBeFalse()
        ->and(config('sanctum.routes'))->toBeFalse();

    test()->get('/sanctum/csrf-cookie', ['Origin' => Browser::APP_ORIGIN])->assertNotFound();
});

it('derives CORS, stateful and Reverb origins from any FRONTEND_URLS value', function () {
    $env = ['FRONTEND_URLS' => 'https://app.example.ph, https://beta.example.ph:8443', 'REVERB_ALLOWED_ORIGINS' => null];

    expect(configWithEnv('cors.php', $env)['allowed_origins'])->toEqualCanonicalizing(['https://app.example.ph', 'https://beta.example.ph:8443'])
        ->and(configWithEnv('sanctum.php', $env)['stateful'])->toEqualCanonicalizing(['app.example.ph', 'beta.example.ph:8443'])
        ->and(configWithEnv('reverb.php', $env)['apps']['apps'][0]['allowed_origins'])->toEqualCanonicalizing(['app.example.ph', 'beta.example.ph']);
});

// --- Reverb ----------------------------------------------------------------------------------

it('defaults Reverb\'s allowed origins to the frontend hosts', function () {
    expect(config('reverb.apps.apps.0.allowed_origins'))->toEqualCanonicalizing(['app.bayanihan.test', 'localhost']);
});

it('lets REVERB_ALLOWED_ORIGINS override the derived Reverb origins', function () {
    $config = configWithEnv('reverb.php', ['FRONTEND_URLS' => 'https://app.example.ph', 'REVERB_ALLOWED_ORIGINS' => 'ws.example.ph']);

    expect($config['apps']['apps'][0]['allowed_origins'])->toBe(['ws.example.ph']);
});

it('documents FRONTEND_URLS in .env.example with the local default', function () {
    expect((string) file_get_contents(base_path('.env.example')))
        ->toMatch('/^FRONTEND_URLS=http:\/\/app\.bayanihan\.test,http:\/\/localhost:5173$/m');
});

it('falls back to the local origins only on local and testing (:dataset)', function (string $env, array $expected) {
    $vars = ['APP_ENV' => $env, 'FRONTEND_URLS' => null, 'REVERB_ALLOWED_ORIGINS' => null];

    expect(configWithEnv('cors.php', $vars)['allowed_origins'])->toBe($expected)
        ->and(configWithEnv('bayanihan.php', $vars)['frontend_urls'])->toBe($expected)
        ->and(configWithEnv('sanctum.php', $vars)['stateful'])->toBe($expected === [] ? [] : ['app.bayanihan.test', 'localhost:5173'])
        ->and(configWithEnv('reverb.php', $vars)['apps']['apps'][0]['allowed_origins'])->toBe($expected === [] ? [] : ['app.bayanihan.test', 'localhost']);
})->with([
    'local' => ['local', [Browser::APP_ORIGIN, Browser::VITE_ORIGIN]],
    'testing' => ['testing', [Browser::APP_ORIGIN, Browser::VITE_ORIGIN]],
    'staging' => ['staging', []],
    'production' => ['production', []],
]);

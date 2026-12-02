<?php

use App\Http\Middleware\EnsureAdminActive;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTwoFactor;
use App\Models\User;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Knuckles\Camel\Camel;
use Knuckles\Scribe\Tools\DocumentationConfig;
use Knuckles\Scribe\Tools\PathConfig;
use Knuckles\Scribe\Writing\Writer;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Phase 10 plan task 9 (Q6, D5): the app developer gets the OpenAPI file and
| the Postman collection from docs/api/ (committed), and the HTML docs on
| local and staging behind the console sign-in (any staff role). No docs
| route in production.
|
| Contract:
| - `php artisan docs:publish` runs scribe:generate and copies
|   openapi.yaml and collection.json to docs/api/. The test checks the
|   command is registered and that the committed files are current (every
|   api.v1.* route listed); it does not run the command, which would rewrite
|   the committed files.
| - docs/api/openapi.yaml lists every api.v1.* route (method + path, path
|   parameters compared by position since Scribe renames them); none is
|   excluded. Each operation has a tag (group), a summary and at least one
|   response. The webhook operation's description says it is for the
|   payment provider only.
| - Privacy scan of both files: no PH mobile number (+63 9xx / 09xx, also
|   spaced or dashed), no `legal_name` or `birth_date`, no account_number
|   example with 8 or more digits in a row, no coordinate with 5 or more
|   decimals near Dumaguete (9.x / 10.x latitude, 123.x longitude).
| - scribe.laravel.add_routes is true on local and staging (and in the test
|   environment), false in production even with SCRIBE_ADD_ROUTES=true.
| - The docs routes (scribe, scribe.postman, scribe.openapi) carry web,
|   auth:admin, EnsureAdminActive, RequirePasswordChange, RequireTwoFactor
|   and throttle:admin-requests. A guest goes to the admin sign-in. An app
|   user (token or web session) is never staff and is sent to the admin
|   sign-in too, as on the ops pages (the plan's "403" wording: with
|   auth:admin first, an app user is a guest to the console). Any staff role
|   with a confirmed 2FA opens them.
| - scribe.intro_text explains Bearer tokens, Accept: application/json, the
|   error shape, Idempotency-Key, cursor pagination, the rate limits with
|   TOO_MANY_REQUESTS, and ulid route keys.
*/

const DOCS_PH_MOBILE = '/(?<!\d)(\+?63|0)[ -]?9\d{2}[ -]?\d{3}[ -]?\d{4}(?!\d)/';

beforeEach(function () {
    R::boot();
    app('view')->getFinder()->prependLocation(base_path('tests/Support/views'));
});

function docsFile(string $name): string
{
    $path = base_path("docs/api/{$name}");
    expect(is_file($path))->toBeTrue("docs/api/{$name} is missing; run php artisan docs:publish");

    return (string) file_get_contents($path);
}

/**
 * @return array<string, mixed>
 */
function docsOpenApi(): array
{
    $spec = Yaml::parse(docsFile('openapi.yaml'));
    expect($spec)->toBeArray()->toHaveKey('paths');

    return $spec;
}

function docsNormalise(string $path): string
{
    return preg_replace('/\{[^}]+\}/', '{}', '/'.ltrim($path, '/')) ?? $path;
}

/**
 * @return list<string> "METHOD /path/{}" for every api.v1.* route
 */
function docsRouteOperations(): array
{
    $operations = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        /** @var LaravelRoute $route */
        if (! str_starts_with((string) $route->getName(), 'api.v1.')) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $operations[] = strtolower($method).' '.docsNormalise($route->uri());
        }
    }

    sort($operations);

    return array_values(array_unique($operations));
}

/**
 * @return array<string, array<string, mixed>> "method /path/{}" => operation
 */
function docsSpecOperations(): array
{
    $operations = [];

    foreach (docsOpenApi()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            if (in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                $operations[$method.' '.docsNormalise($path)] = $operation;
            }
        }
    }

    return $operations;
}

function docsConfigWith(array $env): array
{
    $saved = [];

    foreach ($env as $key => $value) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            continue;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    try {
        return require config_path('scribe.php');
    } finally {
        foreach ($saved as $key => [$e, $s, $p]) {
            if ($e === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $e;
            }

            if ($s === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $s;
            }

            putenv($p === false ? $key : "{$key}={$p}");
        }
    }
}

// --- published files ----------------------------------------------------------------------

it('registers the docs:publish command', function () {
    expect(Artisan::all())->toHaveKey('docs:publish');
});

it('publishes an OpenAPI file that parses', function () {
    expect(docsOpenApi()['openapi'] ?? null)->toStartWith('3.');
});

it('lists every api.v1 route in the published OpenAPI file', function () {
    $documented = array_keys(docsSpecOperations());

    expect(array_values(array_diff(docsRouteOperations(), $documented)))->toBe([]);
});

it('lists nothing in the published OpenAPI file that is not an api.v1 route', function () {
    $documented = array_keys(docsSpecOperations());

    expect(array_values(array_diff($documented, docsRouteOperations())))->toBe([]);
});

it('gives every documented operation a group, a summary and a response', function () {
    $incomplete = [];

    foreach (docsSpecOperations() as $key => $operation) {
        if (($operation['tags'] ?? []) === [] || trim((string) ($operation['summary'] ?? '')) === '' || ($operation['responses'] ?? []) === []) {
            $incomplete[] = $key;
        }
    }

    expect($incomplete)->toBe([]);
});

it('documents the webhook as provider-only', function () {
    $webhook = collect(docsSpecOperations())->first(fn ($operation, $key) => str_starts_with($key, 'post /api/v1/webhooks/'));

    expect($webhook)->not->toBeNull()
        ->and(strtolower((string) ($webhook['description'] ?? '').' '.($webhook['summary'] ?? '')))->toContain('provider');
});

it('publishes a Postman collection that parses', function () {
    $collection = json_decode(docsFile('collection.json'), true);

    expect($collection)->toBeArray()->toHaveKey('item')
        ->and($collection['item'])->not->toBe([]);
});

it('keeps phone numbers out of :dataset', function (string $file) {
    expect(preg_match_all(DOCS_PH_MOBILE, docsFile($file), $m) ? $m[0] : [])->toBe([]);
})->with(['openapi.yaml', 'collection.json']);

it('keeps legal names and birth dates out of :dataset', function (string $file) {
    expect(docsFile($file))->not->toContain('legal_name')->not->toContain('birth_date');
})->with(['openapi.yaml', 'collection.json']);

function docsAccountNumberExamples(mixed $node, bool $under = false): array
{
    if (! is_array($node)) {
        return $under && is_scalar($node) ? [(string) $node] : [];
    }

    $found = [];

    foreach ($node as $key => $value) {
        if ($key === 'account_number') {
            $found = [...$found, ...docsAccountNumberExamples($value, true)];
        } elseif ($under && in_array($key, ['example', 'examples', 'default'], true)) {
            $found = [...$found, ...docsAccountNumberExamples($value, true)];
        } else {
            $found = [...$found, ...docsAccountNumberExamples($value, false)];
        }
    }

    return $found;
}

function docsLongDigits(array $values): array
{
    return array_values(array_filter($values, fn (string $value) => preg_match('/\d{8,}/', preg_replace('/[\s-]/', '', $value) ?? '') === 1));
}

it('keeps full account numbers out of the OpenAPI examples', function () {
    expect(docsLongDigits(docsAccountNumberExamples(docsOpenApi())))->toBe([]);
});

it('keeps full account numbers out of the Postman collection', function () {
    preg_match_all('/account_number\\\\?["\']?\s*[:=]\s*\\\\?["\']?([^"\'\\\\,}\n]*)/', docsFile('collection.json'), $m);

    expect(docsLongDigits($m[1]))->toBe([]);
});

it('keeps exact coordinates out of :dataset', function (string $file) {
    preg_match_all('/(?<![\d.])(?:9|10|123)\.\d{5,}/', docsFile($file), $m);

    expect($m[0])->toBe([]);
})->with(['openapi.yaml', 'collection.json']);

it('explains auth, headers, errors, idempotency, paging, limits and route keys in the intro', function () {
    $intro = (string) config('scribe.intro_text');

    expect($intro)->toContain('Bearer')
        ->toContain('Accept: application/json')
        ->toContain('Idempotency-Key')
        ->toContain('TOO_MANY_REQUESTS')
        ->toContain('"code"')
        ->toMatch('/cursor/i')
        ->toMatch('/ulid/i');
});

it('documents a neutral base URL unless SCRIBE_BASE_URL names one', function () {
    expect(docsConfigWith(['SCRIBE_BASE_URL' => null])['base_url'])->toBe('https://api.example.test')
        ->and(docsConfigWith(['SCRIBE_BASE_URL' => 'https://staging-api.example.ph'])['base_url'])->toBe('https://staging-api.example.ph');
});

it('publishes the neutral base URL, not a developer host, in :dataset', function (string $file) {
    expect(str_replace('\\/', '/', docsFile($file)))->toContain('https://api.example.test')->not->toContain('bayanihan-api.test');
})->with(['openapi.yaml', 'collection.json']);

it('generates the same Postman collection on every run', function () {
    $writer = new Writer(new DocumentationConfig(config('scribe')), new PathConfig('scribe'));
    $groups = Camel::prepareGroupedEndpointsForOutput(Camel::loadEndpointsIntoGroups(base_path('.scribe/endpoints')));

    expect($writer->generatePostmanCollection($groups))->toBe($writer->generatePostmanCollection($groups));
});

it('publishes the pinned Postman collection id', function () {
    expect(json_decode(docsFile('collection.json'), true)['info']['_postman_id'] ?? null)
        ->toBe(config('scribe.postman.overrides')['info._postman_id'] ?? 'unpinned');
});

it('lists the per-address reports limit in the intro\'s rate-limit table', function () {
    expect((string) config('scribe.intro_text'))->toMatch('/\\| Ratings \\/ disputes \\/ reports \\|[^\\n]*100 an hour per address/');
});

// --- /docs access ----------------------------------------------------------------------------

it('turns the docs routes on for :dataset', function (string $env) {
    expect(docsConfigWith(['APP_ENV' => $env, 'SCRIBE_ADD_ROUTES' => null])['laravel']['add_routes'])->toBeTrue();
})->with(['local', 'staging']);

it('turns the docs routes on for the test environment', function () {
    expect(docsConfigWith(['APP_ENV' => 'testing', 'SCRIBE_ADD_ROUTES' => null])['laravel']['add_routes'])->toBeTrue();
});

it('keeps the docs routes off for an APP_ENV outside local, staging and testing: :dataset', function (?string $env) {
    expect(docsConfigWith(['APP_ENV' => $env, 'SCRIBE_ADD_ROUTES' => 'true'])['laravel']['add_routes'])->toBeFalse();
})->with(['Production', 'prod', 'live', 'PRODUCTION', 'demo', null]);

it('keeps the docs routes off on local when SCRIBE_ADD_ROUTES is false', function () {
    expect(docsConfigWith(['APP_ENV' => 'local', 'SCRIBE_ADD_ROUTES' => 'false'])['laravel']['add_routes'])->toBeFalse();
});

it('keeps the docs routes off in production', function () {
    expect(docsConfigWith(['APP_ENV' => 'production', 'SCRIBE_ADD_ROUTES' => null])['laravel']['add_routes'])->toBeFalse();
});

it('keeps the docs routes off in production even when SCRIBE_ADD_ROUTES asks for them', function () {
    expect(docsConfigWith(['APP_ENV' => 'production', 'SCRIBE_ADD_ROUTES' => 'true'])['laravel']['add_routes'])->toBeFalse();
});

it('puts the console sign-in stack and the admin-requests limiter on the :dataset route', function (string $name) {
    $route = app('router')->getRoutes()->getByName($name);

    expect($route)->not->toBeNull("Route {$name} is not registered")
        ->and($route->gatherMiddleware())->toContain('web', 'auth:admin', 'throttle:admin-requests', EnsureAdminActive::class, RequirePasswordChange::class, RequireTwoFactor::class);
})->with(['scribe', 'scribe.postman', 'scribe.openapi']);

it('sends a guest from :dataset to the admin sign-in', function (string $uri) {
    AF::assertRedirectsToLogin($this->get($uri));
})->with(['/docs', '/docs.openapi', '/docs.postman']);

it('never shows :dataset to an app user signed in with a token', function (string $uri) {
    $token = User::factory()->tier2()->create()->createToken('Rosa phone')->plainTextToken;

    AF::assertRedirectsToLogin($this->withToken($token)->get($uri));
})->with(['/docs', '/docs.openapi']);

it('never shows :dataset to an app user with a web session', function (string $uri) {
    $this->actingAs(User::factory()->tier2()->create(), 'web');

    AF::assertRedirectsToLogin($this->get($uri));
})->with(['/docs', '/docs.openapi']);

it('sends staff without a confirmed 2FA from the docs to the setup page', function () {
    AF::assertRedirectsToSetup(AF::get(AF::staff('moderator', twoFactor: false), '/docs'));
});

it('opens the HTML docs for a :dataset', function (string $role) {
    $response = AF::get(AF::staff($role), '/docs');

    $response->assertOk();
    expect($response->getContent())->toContain('Bayanihan API docs (test stub)');
})->with(['owner', 'admin', 'moderator']);

it('serves the OpenAPI file and the collection to a moderator', function () {
    Storage::fake('local');
    Storage::disk('local')->put('scribe/openapi.yaml', "openapi: 3.0.3\n");
    Storage::disk('local')->put('scribe/collection.json', '{"item": []}');
    $staff = AF::staff('moderator');

    AF::get($staff, '/docs.openapi')->assertOk();
    AF::get(null, '/docs.postman')->assertOk();
});

// --- run I1b: reference lists and consent ----------------------------------------------------

it('documents the reference lists, the consent endpoint and the ID consent field', function () {
    $paths = docsOpenApi()['paths'];

    expect($paths)->toHaveKeys(['/api/v1/barangays', '/api/v1/categories', '/api/v1/me/consents'])
        ->and(json_encode($paths['/api/v1/me/consents']['post']['requestBody']))->toContain('terms_version')->toContain('privacy_version')
        ->and(json_encode($paths['/api/v1/me/verification']['post']['requestBody']))->toContain('id_consent_version');
});

it('documents the consent block and CONSENT_REQUIRED, with keys that exist', function () {
    $spec = docsFile('openapi.yaml');

    expect($spec)->toContain('CONSENT_REQUIRED')
        ->toContain('consent_required')
        ->toContain('accepted_at')
        ->toContain('poblacion-1')
        ->toContain('errands_delivery')
        ->not->toMatch('/(key|example): poblacion$/m')
        ->not->toMatch('/(key: |- )errands$/m');
});

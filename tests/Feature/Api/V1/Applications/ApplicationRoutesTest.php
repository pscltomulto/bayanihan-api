<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RejectClosedAccount;
use App\Http\Middleware\TouchLastActive;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Support\ApplicationFixtures as A;

/*
| The route table of plan section "Contracts": names, methods, URIs, throttles
| and the middleware stack. No fixtures boot here, so config('filesystems') is
| the real one.
*/

dataset('application routes', [
    'tasks.applications.store' => ['tasks.applications.store', 'POST', 'api/v1/tasks/{task}/applications', 'throttle:applications', true],
    'tasks.applications.index' => ['tasks.applications.index', 'GET', 'api/v1/tasks/{task}/applications', 'throttle:api-reads', false],
    'tasks.applications.close' => ['tasks.applications.close', 'POST', 'api/v1/tasks/{task}/applications/close', 'throttle:application-decisions', true],
    'tasks.withdraw' => ['tasks.withdraw', 'POST', 'api/v1/tasks/{task}/withdraw', 'throttle:application-decisions', true],
    'applications.show' => ['applications.show', 'GET', 'api/v1/applications/{application}', 'throttle:api-reads', false],
    'applications.destroy' => ['applications.destroy', 'DELETE', 'api/v1/applications/{application}', 'throttle:applications', true],
    'applications.shortlist' => ['applications.shortlist', 'POST', 'api/v1/applications/{application}/shortlist', 'throttle:application-decisions', true],
    'applications.accept' => ['applications.accept', 'POST', 'api/v1/applications/{application}/accept', 'throttle:application-decisions', true],
    'applications.messages.index' => ['applications.messages.index', 'GET', 'api/v1/applications/{application}/messages', 'throttle:api-reads', false],
    'applications.messages.store' => ['applications.messages.store', 'POST', 'api/v1/applications/{application}/messages', 'throttle:application-messages', true],
    'me.applications.index' => ['me.applications.index', 'GET', 'api/v1/me/applications', 'throttle:api-reads', false],
]);

function applicationRoute(string $name): LaravelRoute
{
    return Route::getRoutes()->getByName("api.v1.{$name}") ?? test()->fail("Route api.v1.{$name} is not defined");
}

it('defines the route :dataset with its method, URI, throttle and the auth stack', function (string $name, string $method, string $uri, ?string $throttle, bool $write) {
    $route = applicationRoute($name);
    $middleware = $route->gatherMiddleware();

    expect($route->uri())->toBe($uri)
        ->and($route->methods())->toContain($method)
        ->and($middleware)->toContain('auth:sanctum')
        ->toContain(RejectClosedAccount::class)
        ->toContain(TouchLastActive::class);

    if ($write) {
        expect($middleware)->toContain(EnsureUserIsActive::class);
    } else {
        expect($middleware)->not->toContain(EnsureUserIsActive::class);
    }

    if ($throttle === null) {
        expect(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBe([]);
    } else {
        expect($middleware)->toContain($throttle);
    }
})->with('application routes');

it('constrains the task and application route keys to ulids', function () {
    foreach (['tasks.applications.store' => 'task', 'applications.show' => 'application', 'applications.accept' => 'application', 'tasks.withdraw' => 'task'] as $name => $parameter) {
        expect(applicationRoute($name)->wheres)->toHaveKey($parameter);
    }
});

it('serves the photo route by a signed url alone, with no authentication', function () {
    $route = applicationRoute('applications.photos.show');
    $middleware = $route->gatherMiddleware();

    expect($route->uri())->toBe('api/v1/applications/{application}/photos/{sort}')
        ->and($route->methods())->toContain('GET')
        ->and($middleware)->toContain('signed')
        ->not->toContain('auth:sanctum')
        ->not->toContain(EnsureUserIsActive::class);
});

it('registers the three limiters, keyed by the user, with the documented rates (:dataset)', function (string $limiter, int $perHour) {
    $resolver = RateLimiter::limiter($limiter);
    expect($resolver)->not->toBeNull("Limiter {$limiter} is not registered");

    $request = Request::create('/');
    $request->setUserResolver(fn () => (new User)->forceFill(['id' => 41]));
    $other = Request::create('/');
    $other->setUserResolver(fn () => (new User)->forceFill(['id' => 42]));
    $limit = $resolver($request);

    expect($limit->maxAttempts)->toBe($perHour)
        ->and($limit->decaySeconds)->toBe(3600)
        ->and($limit->key)->toContain('41')
        ->and($resolver($other)->key)->not->toBe($limit->key);
})->with([
    'applications' => ['applications', 20],
    'application-messages' => ['application-messages', 30],
    'application-decisions' => ['application-decisions', 60],
]);

it('keeps the application photos on a private local disk with no url', function () {
    $disk = config('filesystems.disks.applications');

    expect($disk)->toBeArray('The applications disk is not configured')
        ->and($disk['driver'])->toBe('local')
        ->and($disk['root'])->toBe(storage_path('app/applications'))
        ->and($disk['visibility'] ?? 'private')->toBe('private')
        ->and($disk)->not->toHaveKey('url');
});

it('lists the fixtures routes the tests rely on', function () {
    expect(A::ROUTES)->toHaveCount(12);
});

it('throttles the photo route with the application-photos limiter, 60 a minute per application and address', function () {
    expect(applicationRoute('applications.photos.show')->gatherMiddleware())->toContain('throttle:application-photos');

    $resolver = RateLimiter::limiter('application-photos');
    expect($resolver)->not->toBeNull();

    $make = function (string $ulid, string $ip) use ($resolver) {
        $request = Request::create("/api/v1/applications/{$ulid}/photos/0", 'GET', server: ['REMOTE_ADDR' => $ip]);
        $request->setRouteResolver(fn () => (new LaravelRoute('GET', 'api/v1/applications/{application}/photos/{sort}', []))->bind($request));

        return $resolver($request);
    };
    $limit = $make('01JBG2A7K3M5N7P9Q1R3S5T7V9', '10.0.0.1');

    expect($limit->maxAttempts)->toBe(60)
        ->and($limit->decaySeconds)->toBe(60)
        ->and($limit->key)->not->toBe($make('01JBG2A7K3M5N7P9Q1R3S5T7VA', '10.0.0.1')->key)
        ->and($limit->key)->not->toBe($make('01JBG2A7K3M5N7P9Q1R3S5T7V9', '10.0.0.2')->key);
});

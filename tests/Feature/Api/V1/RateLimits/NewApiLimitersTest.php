<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthFixtures;
use Tests\Support\WorkFixtures as W;

/*
| Phase 10 plan task 7 (Q8): the API routes that had no limiter get one.
| Signed-in routes are keyed by user id, the health check by IP; a refusal is
| 429 TOO_MANY_REQUESTS with Retry-After.
|
| Contract:
| - health 300/min per address group (run I1, owner Q4); auth-tokens 10/min; api-reads 120/min;
|   profile-reads 60/min; profile-writes 30/hour; devices 10/hour;
|   broadcast-auth 60/min (all per user unless said otherwise).
| - One budget per limiter name: GET me and GET me/tasks share api-reads,
|   PATCH me and PUT me/skills share profile-writes, the two token routes
|   share auth-tokens.
| - Each changed API endpoint documents the 429 with an `@response 429`
|   in its controller docblock (Scribe reads it).
*/

beforeEach(function () {
    AuthFixtures::boot();
});

function rlApi(User $user, string $method, string $uri, array $body = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token ?? AuthFixtures::token($user))->json($method, $uri, $body);
}

function rlStatuses(int $times, callable $call): array
{
    $statuses = [];

    foreach (range(1, $times) as $i) {
        $statuses[] = $call($i)->getStatusCode();
    }

    return $statuses;
}

function rlBroadcastBoot(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'test-key', 'secret' => 'test-secret', 'app_id' => '1001',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
            'client_options' => [],
        ],
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
}

it('registers :dataset with the documented rate, keyed per user', function (string $name, int $max, int $decay) {
    $resolver = RateLimiter::limiter($name);
    expect($resolver)->not->toBeNull("Limiter {$name} is not registered");

    $request = Request::create('/');
    $request->setUserResolver(fn () => (new User)->forceFill(['id' => 41]));
    $other = Request::create('/');
    $other->setUserResolver(fn () => (new User)->forceFill(['id' => 42]));

    $limits = array_values(is_array($r = $resolver($request)) ? $r : [$r]);
    $otherLimits = array_values(is_array($o = $resolver($other)) ? $o : [$o]);

    expect($limits)->toHaveCount(1)
        ->and([$limits[0]->maxAttempts, $limits[0]->decaySeconds])->toBe([$max, $decay])
        ->and($limits[0]->key)->toContain('41')
        ->and($otherLimits[0]->key)->not->toBe($limits[0]->key);
})->with([
    'auth-tokens' => ['auth-tokens', 10, 60],
    'api-reads' => ['api-reads', 120, 60],
    'profile-reads' => ['profile-reads', 60, 60],
    'profile-writes' => ['profile-writes', 30, 3600],
    'devices' => ['devices', 10, 3600],
    'broadcast-auth' => ['broadcast-auth', 60, 60],
]);

it('registers health at 300 a minute keyed by address group', function () {
    $resolver = RateLimiter::limiter('health');
    expect($resolver)->not->toBeNull('Limiter health is not registered');

    $a = Request::create('/', server: ['REMOTE_ADDR' => '10.0.0.1']);
    $b = Request::create('/', server: ['REMOTE_ADDR' => '10.0.0.2']);
    $limitA = array_values(is_array($r = $resolver($a)) ? $r : [$r])[0];
    $limitB = array_values(is_array($r = $resolver($b)) ? $r : [$r])[0];

    expect([$limitA->maxAttempts, $limitA->decaySeconds])->toBe([300, 60])
        ->and($limitA->key)->toContain('10.0.0.1')
        ->and($limitB->key)->not->toBe($limitA->key);
});

it('puts :dataset behind throttle::dataset', function (string $route, string $limiter) {
    $found = app('router')->getRoutes()->getByName("api.v1.{$route}");

    expect($found)->not->toBeNull("Route api.v1.{$route} is missing")
        ->and($found->gatherMiddleware())->toContain("throttle:{$limiter}");
})->with([
    ['health', 'health'],
    ['auth.token.destroy', 'auth-tokens'],
    ['auth.tokens.revoke-all', 'auth-tokens'],
    ['me.show', 'api-reads'],
    ['me.verification.show', 'api-reads'],
    ['me.tasks.index', 'api-reads'],
    ['me.jobs.index', 'api-reads'],
    ['me.applications.index', 'api-reads'],
    ['me.notifications.index', 'api-reads'],
    ['users.show', 'profile-reads'],
    ['users.ratings.index', 'profile-reads'],
    ['tasks.show', 'api-reads'],
    ['tasks.applications.index', 'api-reads'],
    ['tasks.messages.index', 'api-reads'],
    ['applications.show', 'api-reads'],
    ['applications.messages.index', 'api-reads'],
    ['disputes.show', 'api-reads'],
    ['me.update', 'profile-writes'],
    ['me.skills.update', 'profile-writes'],
    ['me.devices.store', 'devices'],
]);

it('puts the broadcasting auth route behind throttle:broadcast-auth', function () {
    $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/broadcasting/auth');

    expect($route)->not->toBeNull('api/broadcasting/auth is not registered')
        ->and($route->gatherMiddleware())->toContain('throttle:broadcast-auth');
});

it('documents the 429 on the controller action behind :dataset', function (string $route) {
    $action = app('router')->getRoutes()->getByName("api.v1.{$route}")->getActionName();
    [$class, $method] = str_contains($action, '@') ? explode('@', $action) : [$action, '__invoke'];

    expect((string) (new ReflectionMethod($class, $method))->getDocComment())->toContain('@response 429');
})->with([
    'health', 'auth.token.destroy', 'auth.tokens.revoke-all', 'me.show', 'me.verification.show', 'me.tasks.index',
    'me.jobs.index', 'me.applications.index', 'me.notifications.index', 'users.show', 'users.ratings.index', 'tasks.show',
    'tasks.applications.index', 'tasks.messages.index', 'applications.show', 'applications.messages.index', 'disputes.show',
    'me.update', 'me.skills.update', 'me.devices.store',
]);

// --- health -------------------------------------------------------------------------------

it('answers 300 health checks a minute from one address, then 429 with Retry-After', function () {
    $statuses = rlStatuses(300, fn () => test()->getJson('/api/v1/health'));

    expect($statuses)->toBe(array_fill(0, 300, 200));
    AuthFixtures::assertThrottled(test()->getJson('/api/v1/health'));
});

it('keeps a separate health budget for another address', function () {
    rlStatuses(60, fn () => test()->getJson('/api/v1/health'));

    test()->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])->getJson('/api/v1/health')->assertOk();
});

// --- token management ------------------------------------------------------------------------

it('allows 10 sign-outs a minute per user across both token routes, then 429', function () {
    $user = User::factory()->create();
    $tokens = array_map(fn (int $i) => AuthFixtures::token($user, "phone-{$i}"), range(1, 12));

    $statuses = rlStatuses(9, fn (int $i) => rlApi($user, 'DELETE', '/api/v1/auth/token', token: $tokens[$i - 1]));
    $statuses[] = rlApi($user, 'POST', '/api/v1/auth/tokens/revoke-all', token: $tokens[9])->getStatusCode();

    expect($statuses)->toBe(array_fill(0, 10, 204));

    $fresh = AuthFixtures::token($user, 'phone-after');
    AuthFixtures::assertThrottled(rlApi($user, 'DELETE', '/api/v1/auth/token', token: $fresh));
});

it('keeps a separate token-management budget for another user', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $tokens = array_map(fn (int $i) => AuthFixtures::token($user, "phone-{$i}"), range(1, 10));
    rlStatuses(10, fn (int $i) => rlApi($user, 'DELETE', '/api/v1/auth/token', token: $tokens[$i - 1]));

    rlApi($other, 'DELETE', '/api/v1/auth/token')->assertNoContent();
});

// --- own and shared reads ------------------------------------------------------------------

it('allows 120 reads a minute per user across the read routes, then 429', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);

    $statuses = rlStatuses(119, fn () => rlApi($user, 'GET', '/api/v1/me', token: $token));
    $statuses[] = rlApi($user, 'GET', '/api/v1/me/tasks', token: $token)->getStatusCode();

    expect($statuses)->toBe(array_fill(0, 120, 200));
    AuthFixtures::assertThrottled(rlApi($user, 'GET', '/api/v1/me/notifications', token: $token));
});

it('keeps a separate read budget for another user', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    rlStatuses(120, fn () => rlApi($user, 'GET', '/api/v1/me', token: $token));

    rlApi(User::factory()->create(), 'GET', '/api/v1/me')->assertOk();
});

it('allows 60 profile reads a minute per user, then 429', function () {
    $viewer = User::factory()->create();
    $target = User::factory()->create();
    $token = AuthFixtures::token($viewer);

    $statuses = rlStatuses(59, fn () => rlApi($viewer, 'GET', "/api/v1/users/{$target->ulid}", token: $token));
    $statuses[] = rlApi($viewer, 'GET', "/api/v1/users/{$target->ulid}/ratings", token: $token)->getStatusCode();

    expect($statuses)->toBe(array_fill(0, 60, 200));
    AuthFixtures::assertThrottled(rlApi($viewer, 'GET', "/api/v1/users/{$target->ulid}", token: $token));
});

it('keeps a separate profile-read budget for another user', function () {
    $viewer = User::factory()->create();
    $target = User::factory()->create();
    $token = AuthFixtures::token($viewer);
    rlStatuses(60, fn () => rlApi($viewer, 'GET', "/api/v1/users/{$target->ulid}", token: $token));

    rlApi(User::factory()->create(), 'GET', "/api/v1/users/{$target->ulid}")->assertOk();
});

it('counts profile reads apart from own reads', function () {
    $viewer = User::factory()->create();
    $target = User::factory()->create();
    $token = AuthFixtures::token($viewer);
    rlStatuses(60, fn () => rlApi($viewer, 'GET', "/api/v1/users/{$target->ulid}", token: $token));

    rlApi($viewer, 'GET', '/api/v1/me', token: $token)->assertOk();
});

// --- profile writes and devices --------------------------------------------------------------

it('allows 30 profile writes an hour per user across PATCH me and PUT me/skills, then 429', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);

    $statuses = rlStatuses(29, fn (int $i) => rlApi($user, 'PATCH', '/api/v1/me', ['display_name' => "Maria {$i}"], $token));
    $statuses[] = rlApi($user, 'PUT', '/api/v1/me/skills', ['categories' => []], $token)->getStatusCode();

    expect($statuses)->toBe(array_fill(0, 30, 200));
    AuthFixtures::assertThrottled(rlApi($user, 'PATCH', '/api/v1/me', ['display_name' => 'Maria Santos'], $token));
});

it('keeps a separate profile-write budget for another user', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    rlStatuses(30, fn (int $i) => rlApi($user, 'PATCH', '/api/v1/me', ['display_name' => "Maria {$i}"], $token));

    rlApi(User::factory()->create(), 'PATCH', '/api/v1/me', ['display_name' => 'Jose Reyes'])->assertOk();
});

it('allows 10 device registrations an hour per user, then 429', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $fcm = fn (int $i) => str_pad((string) $i, 22, 'a').':APA91'.str_repeat('b', 60);

    $statuses = rlStatuses(10, fn (int $i) => rlApi($user, 'POST', '/api/v1/me/devices', ['fcm_token' => $fcm($i), 'platform' => 'android'], $token));

    expect($statuses)->toBe(array_fill(0, 10, 201));
    AuthFixtures::assertThrottled(rlApi($user, 'POST', '/api/v1/me/devices', ['fcm_token' => $fcm(11), 'platform' => 'android'], $token));
});

it('keeps a separate device budget for another user', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $fcm = fn (int $i) => str_pad((string) $i, 22, 'c').':APA91'.str_repeat('d', 60);
    rlStatuses(10, fn (int $i) => rlApi($user, 'POST', '/api/v1/me/devices', ['fcm_token' => $fcm($i), 'platform' => 'android'], $token));

    rlApi(User::factory()->create(), 'POST', '/api/v1/me/devices', ['fcm_token' => $fcm(99), 'platform' => 'android'])->assertCreated();
});

// --- broadcasting auth -----------------------------------------------------------------------

it('allows 60 channel authorisations a minute per user, then 429', function () {
    W::boot();
    rlBroadcastBoot();
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    $token = AuthFixtures::token($poster);
    $body = ['socket_id' => '1234.5678', 'channel_name' => "private-task.{$task->ulid}.{$worker->ulid}"];

    $statuses = rlStatuses(60, fn () => rlApi($poster, 'POST', '/api/broadcasting/auth', $body, $token));

    expect($statuses)->toBe(array_fill(0, 60, 200));
    AuthFixtures::assertThrottled(rlApi($poster, 'POST', '/api/broadcasting/auth', $body, $token));
});

it('keeps a separate channel-authorisation budget for the other side of the pairing', function () {
    W::boot();
    rlBroadcastBoot();
    [$poster, $worker] = W::pair();
    $task = W::assigned($poster, $worker);
    $token = AuthFixtures::token($poster);
    $body = ['socket_id' => '1234.5678', 'channel_name' => "private-task.{$task->ulid}.{$worker->ulid}"];
    rlStatuses(60, fn () => rlApi($poster, 'POST', '/api/broadcasting/auth', $body, $token));

    rlApi($worker, 'POST', '/api/broadcasting/auth', $body)->assertOk();
});

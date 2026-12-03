<?php

use App\Enums\UserStatus;
use App\Http\Middleware\EnsureConsentCurrent;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\Barangay;
use App\Models\CashIn;
use App\Models\Device;
use App\Models\Task;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;
use Tests\Support\WalletFixtures;

/*
| Run I1b task 4: every write needs the current Terms and Privacy acceptance
| (decision 0012, Q6).
|
| Contract:
| - EnsureConsentCurrent runs after EnsureUserIsActive on every route of the
|   write group: without the current acceptance a write answers 403
|   CONSENT_REQUIRED in the standard envelope and changes nothing.
| - Reads, sign-out and POST /me/consents stay open, so the app can render
|   "Before you start" and the user can decline.
| - A suspended user without consent gets ACCOUNT_SUSPENDED (suspension wins).
| - A version bump blocks writes again until the new version is accepted.
*/

beforeEach(function () {
    AuthFixtures::boot();
    WalletFixtures::boot();
    Storage::fake('public');
    Storage::fake('private');
});

function gateCall(User $user, string $method, string $uri, array $body = [], array $headers = [])
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->json($method, $uri, $body, $headers);
}

function writeCalls(): array
{
    return [
        'PATCH /me' => ['PATCH', '/api/v1/me', ['bio' => 'Bagong bio']],
        'PUT /me/skills' => ['PUT', '/api/v1/me/skills', ['categories' => []]],
        'POST /me/photo' => ['POST', '/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('me.jpg')]],
        'POST /me/verification' => ['POST', '/api/v1/me/verification', [
            'id_type' => 'philsys',
            'id_image' => UploadedFile::fake()->image('id.jpg'),
            'selfie' => UploadedFile::fake()->image('selfie.jpg'),
            'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
        ]],
        'POST /tasks' => ['POST', '/api/v1/tasks', ['title' => 'Linis ng bakuran'], ['Idempotency-Key' => 'gate-task-1']],
        'POST /wallet/cash-ins' => ['POST', '/api/v1/wallet/cash-ins', ['points' => 500, 'channel' => 'gcash'], ['Idempotency-Key' => 'gate-cash-in-1']],
    ];
}

it('refuses every write from a user who has not accepted with 403 CONSENT_REQUIRED and changes nothing', function (string $name) {
    [$method, $uri, $body, $headers] = writeCalls()[$name] + [3 => []];
    $user = User::factory()->tier1()->withoutConsent()->create(['bio' => 'Lumang bio']);

    $response = gateCall($user, $method, $uri, $body, $headers);

    assertErrorShape($response, 403, 'CONSENT_REQUIRED');
    expect($response->json('message'))->toBe('Accept the Terms of Service and Privacy notice to continue.')
        ->and($user->refresh()->bio)->toBe('Lumang bio')
        ->and($user->photo_path)->toBeNull()
        ->and(Verification::query()->count())->toBe(0)
        ->and(Task::query()->count())->toBe(0)
        ->and(CashIn::query()->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with(['PATCH /me', 'PUT /me/skills', 'POST /me/photo', 'POST /me/verification', 'POST /tasks', 'POST /wallet/cash-ins']);

it('keeps reads, sign-out and the consent endpoint open', function (string $method, string $uri, int $status) {
    Barangay::factory()->create();
    $user = User::factory()->withoutConsent()->create();

    $response = gateCall($user, $method, $uri, $uri === '/api/v1/me/consents' ? [
        'terms_version' => (string) config('bayanihan.legal.terms_version'),
        'privacy_version' => (string) config('bayanihan.legal.privacy_version'),
    ] : []);

    $response->assertStatus($status);
})->with([
    'GET /me' => ['GET', '/api/v1/me', 200],
    'GET /barangays' => ['GET', '/api/v1/barangays', 200],
    'GET /categories' => ['GET', '/api/v1/categories', 200],
    'GET /tasks' => ['GET', '/api/v1/tasks', 200],
    'GET /wallet' => ['GET', '/api/v1/wallet', 200],
    'POST /me/consents' => ['POST', '/api/v1/me/consents', 200],
    'DELETE /auth/token' => ['DELETE', '/api/v1/auth/token', 204],
]);

it('lets the writes through after acceptance and blocks them again after a bump', function () {
    $user = User::factory()->withoutConsent()->create();

    assertErrorShape(gateCall($user, 'PATCH', '/api/v1/me', ['bio' => 'Una']), 403, 'CONSENT_REQUIRED');

    gateCall($user, 'POST', '/api/v1/me/consents', [
        'terms_version' => (string) config('bayanihan.legal.terms_version'),
        'privacy_version' => (string) config('bayanihan.legal.privacy_version'),
    ])->assertOk();

    gateCall($user, 'PATCH', '/api/v1/me', ['bio' => 'Pangalawa'])->assertOk();

    config()->set('bayanihan.legal.terms_version', '2027-03-01');

    assertErrorShape(gateCall($user, 'PATCH', '/api/v1/me', ['bio' => 'Pangatlo']), 403, 'CONSENT_REQUIRED');
    expect($user->refresh()->bio)->toBe('Pangalawa');
});

it('answers ACCOUNT_SUSPENDED, not CONSENT_REQUIRED, to a suspended user without consent', function () {
    $user = User::factory()->withoutConsent()->create(['status' => UserStatus::Suspended]);

    assertErrorShape(gateCall($user, 'PATCH', '/api/v1/me', ['bio' => 'x']), 403, 'ACCOUNT_SUSPENDED');
});

it('puts EnsureConsentCurrent after EnsureUserIsActive on every write-group route', function () {
    $writes = array_filter(
        app('router')->getRoutes()->getRoutes(),
        fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/v1/') && in_array(EnsureUserIsActive::class, $r->gatherMiddleware(), true),
    );
    $missing = [];

    expect($writes)->not->toBeEmpty();

    foreach ($writes as $route) {
        $middleware = $route->gatherMiddleware();
        $active = array_search(EnsureUserIsActive::class, $middleware, true);
        $consent = array_search(EnsureConsentCurrent::class, $middleware, true);

        if ($consent === false || $consent < $active) {
            $missing[] = $route->getName();
        }
    }

    expect($missing)->toBe([]);
});

it('leaves the consent endpoint and sign-out outside the gate', function (string $name) {
    expect(app('router')->getRoutes()->getByName("api.v1.{$name}")->gatherMiddleware())->not->toContain(EnsureConsentCurrent::class);
})->with(['me.consents.store', 'auth.token.destroy', 'auth.tokens.revoke-all', 'me.show']);

it('gates every non-GET api/v1 route that needs a signed-in, active user', function () {
    $open = ['api.v1.auth.token.destroy', 'api.v1.auth.tokens.revoke-all', 'api.v1.me.consents.store', 'api.v1.me.notifications.read', 'api.v1.tasks.messages.read'];
    $ungated = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $middleware = $route->gatherMiddleware();

        if (! str_starts_with($route->uri(), 'api/v1/') || ! in_array('auth:sanctum', $middleware, true) || in_array($route->getName(), $open, true)) {
            continue;
        }

        if (array_diff($route->methods(), ['GET', 'HEAD']) !== [] && ! in_array(EnsureConsentCurrent::class, $middleware, true)) {
            $ungated[] = $route->getName();
        }
    }

    expect($ungated)->toBe([]);
});

it('stores no device before the Privacy notice is accepted, and lets a suspended consented user register one', function () {
    $user = User::factory()->withoutConsent()->create();
    $body = ['fcm_token' => 'fcm-consent-gate-0001', 'platform' => 'android'];

    assertErrorShape(gateCall($user, 'POST', '/api/v1/me/devices', $body), 403, 'CONSENT_REQUIRED');
    expect(Device::query()->where('user_id', $user->id)->count())->toBe(0);

    $suspended = User::factory()->create(['status' => UserStatus::Suspended]);
    gateCall($suspended, 'POST', '/api/v1/me/devices', ['fcm_token' => 'fcm-consent-gate-0002', 'platform' => 'android'])->assertSuccessful();
});

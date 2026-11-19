<?php

use App\Http\Middleware\EndIdleAdminSession;
use App\Http\Middleware\EnsureAdminActive;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTwoFactor;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Contracts\JobRepository;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Phase 10 plan task 5 (Q3, Q10, D2): Horizon (/horizon) and Pulse (/pulse)
| sit behind the console's own stack: security headers (an ops CSP variant),
| web, idle sign-out, active staff, auth:admin, password change, confirmed 2FA
| and throttle:ops-pages. Viewing needs ops.view (owner, admin): gates
| viewHorizon and viewPulse receive the staff member. Horizon's writes (any
| non-GET under horizon/api: retry, batch retry, monitoring) need ops.manage
| (owner) and a password confirmed within 15 minutes: an admin gets 403, an
| owner without the step-up is asked to confirm (423 for JSON, a redirect to
| the confirm page otherwise). Guests go to the admin sign-in; an app user's
| token or web session is never staff and gets no further. Livewire's update
| route (Pulse's dashboard) carries the same stack.
*/

const OPS_CONFIRM_URL = '/admin/user/confirm-password';

beforeEach(fn () => R::boot());

function opsCsp(?string $header): array
{
    $directives = [];

    foreach (array_filter(array_map('trim', explode(';', (string) $header))) as $directive) {
        $parts = preg_split('/\s+/', $directive) ?: [];
        $directives[array_shift($parts)] = $parts;
    }

    return $directives;
}

function stepUpAgo(int $seconds): void
{
    test()->withSession(['auth.password_confirmed_at' => now()->subSeconds($seconds)->getTimestamp()]);
}

it('sends a guest to the admin sign-in from :dataset', function (string $uri) {
    AF::assertRedirectsToLogin($this->get($uri));
})->with(['/horizon', '/horizon/failed', '/horizon/api/stats', '/pulse']);

it('answers a guest JSON request to the Horizon API with 401', function () {
    $this->getJson('/horizon/api/stats')->assertUnauthorized();
});

it('never admits an app user signed in with a token to :dataset', function (string $uri) {
    $user = User::factory()->tier2()->create();
    $token = $user->createToken('Rosa phone')->plainTextToken;

    AF::assertRedirectsToLogin($this->withToken($token)->get($uri));
})->with(['/horizon', '/horizon/api/stats', '/pulse']);

it('never admits an app user with a web session to :dataset', function (string $uri) {
    $this->actingAs(User::factory()->tier2()->create(), 'web');

    AF::assertRedirectsToLogin($this->get($uri));
})->with(['/horizon', '/horizon/api/stats', '/pulse']);

it('refuses a moderator :dataset with 403', function (string $uri) {
    AF::get(AF::staff('moderator'), $uri)->assertForbidden();
})->with(['/horizon', '/horizon/api/stats', '/pulse']);

it('sends staff without a confirmed 2FA from :dataset to the setup page', function (string $uri) {
    AF::assertRedirectsToSetup(AF::get(AF::staff('owner', twoFactor: false), $uri));
})->with(['/horizon', '/pulse']);

it('signs out an inactive staff member who opens :dataset', function (string $uri) {
    $staff = AF::staff('admin', active: false);

    AF::assertRedirectsToLogin(AF::get($staff, $uri));

    expect(AF::signedInId())->toBeNull();
})->with(['/horizon', '/pulse']);

it('lets :dataset open the Horizon and Pulse dashboards', function (string $role) {
    $staff = AF::staff($role);

    AF::get($staff, '/horizon')->assertOk();
    AF::get(null, '/pulse')->assertOk();
})->with(['owner', 'admin']);

it('defines viewHorizon and viewPulse for owner and admin staff only', function () {
    $user = User::factory()->tier2()->create();

    foreach (['viewHorizon', 'viewPulse'] as $gate) {
        expect(Gate::forUser(AF::staff('owner'))->allows($gate))->toBeTrue("owner {$gate}")
            ->and(Gate::forUser(AF::staff('admin'))->allows($gate))->toBeTrue("admin {$gate}")
            ->and(Gate::forUser(AF::staff('moderator'))->allows($gate))->toBeFalse("moderator {$gate}")
            ->and(Gate::forUser($user)->allows($gate))->toBeFalse("app user {$gate}")
            ->and(Gate::allows($gate))->toBeFalse("guest {$gate}");
    }
});

it('puts the console stack and the ops-pages limiter on :dataset', function (string $key) {
    $middleware = (array) config($key);

    expect($middleware)->toContain('web', 'auth:admin', 'throttle:ops-pages', EndIdleAdminSession::class, EnsureAdminActive::class, RequirePasswordChange::class, RequireTwoFactor::class)
        ->and(array_search('auth:admin', $middleware, true))->toBeLessThan(array_search(RequireTwoFactor::class, $middleware, true));
})->with(['horizon.middleware', 'pulse.middleware']);

// --- Horizon writes (Q3: owner only, with step-up) --------------------------------------

it('refuses an admin :dataset with 403', function (string $method, string $uri) {
    AF::confirmPassword();

    AF::send(AF::staff('admin'), $method, $uri, ['tag' => 'App\\Models\\CashOut:1'], '/horizon')->assertForbidden();
})->with([
    'retrying a failed job' => ['POST', '/horizon/api/jobs/retry/9f1c2b7e-0000-4000-8000-000000000001'],
    'retrying a batch' => ['POST', '/horizon/api/batches/retry/9f1c2b7e-0000-4000-8000-000000000002'],
    'adding a monitored tag' => ['POST', '/horizon/api/monitoring'],
    'removing a monitored tag' => ['DELETE', '/horizon/api/monitoring/App%5CModels%5CCashOut:1'],
]);

it('asks an owner without a recent step-up to confirm the password before a retry', function () {
    $owner = AF::staff('owner');
    $this->mock(JobRepository::class)->shouldNotReceive('findFailed');

    AF::actingAs($owner);
    $this->postJson('/horizon/api/jobs/retry/9f1c2b7e-0000-4000-8000-000000000001')->assertStatus(423);
    $this->post('/horizon/api/jobs/retry/9f1c2b7e-0000-4000-8000-000000000001')->assertRedirect(OPS_CONFIRM_URL);
});

it('asks again once the 15-minute step-up window has passed', function () {
    $owner = AF::staff('owner');
    $this->mock(JobRepository::class)->shouldNotReceive('findFailed');
    stepUpAgo(901);

    AF::actingAs($owner);
    $this->postJson('/horizon/api/jobs/retry/9f1c2b7e-0000-4000-8000-000000000001')->assertStatus(423);
});

it('lets an owner with a recent step-up retry a failed job', function () {
    $owner = AF::staff('owner');
    $this->mock(JobRepository::class)->shouldReceive('findFailed')->once()->with('9f1c2b7e-0000-4000-8000-000000000001')->andReturn(null);
    stepUpAgo(60);

    AF::actingAs($owner);
    $this->postJson('/horizon/api/jobs/retry/9f1c2b7e-0000-4000-8000-000000000001')->assertOk();
});

// --- headers, the Livewire update route and the sidebar --------------------------------

it('sends the console security headers on the Horizon dashboard', function () {
    $response = AF::get(AF::staff('admin'), '/horizon');
    $csp = opsCsp($response->headers->get('Content-Security-Policy'));

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($csp['frame-ancestors'] ?? null)->toBe(["'none'"])
        ->and($csp['object-src'] ?? null)->toBe(["'none'"])
        ->and($csp['form-action'] ?? null)->toBe(["'self'"]);
});

it('keeps the strict CSP on console pages', function () {
    $staff = AF::staff('admin');
    AF::get($staff, '/horizon');

    $csp = opsCsp(AF::get($staff, '/admin')->headers->get('Content-Security-Policy'));

    expect($csp['script-src'] ?? [])->toContain("'self'")->not->toContain("'unsafe-inline'")->not->toContain("'unsafe-eval'");
});

it('puts the console stack on the Livewire update route and sends a guest to the admin sign-in', function () {
    $route = Route::getRoutes()->getByName('livewire.update');
    expect($route)->not->toBeNull('Livewire (Pulse) is not installed');

    $middleware = $route->gatherMiddleware();
    expect($middleware)->toContain('auth:admin', RequireTwoFactor::class, EnsureAdminActive::class);

    AF::assertRedirectsToLogin($this->post('/'.ltrim($route->uri(), '/'), ['components' => []]));
});

it('links System (Horizon, Pulse) in the console sidebar for ops.view only', function () {
    $layout = (string) file_get_contents(resource_path('js/Layouts/AdminLayout.vue'));

    expect($layout)->toContain("label: 'System'")
        ->toMatch("/href: '\\/horizon',[^}]*ability: 'ops\\.view'/")
        ->toMatch("/href: '\\/pulse',[^}]*ability: 'ops\\.view'/");
});

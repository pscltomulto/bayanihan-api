<?php

use Illuminate\Routing\Route as LaravelRoute;

/*
| Phase 10 plan task 7: a new route without a limiter fails the build.
|
| Contract:
| - Every route under api/v1 carries a throttle:* middleware, except the
|   signed-URL routes (middleware `signed`, which have their own per-object
|   limiter already asserted elsewhere), api.v1.webhooks.store, and the two
|   OTP routes, whose caps live in OtpService (settings-driven per phone,
|   per IP and global; "unchanged (reviewed)" in the plan's table). The
|   broadcasting auth route (api/broadcasting/auth) is covered too.
| - Every route named admin.* carries throttle:admin-requests, or one of the
|   console's stricter named limiters (admin-login, admin-two-factor,
|   admin-confirm-password, admin-id-images, admin-work-photos,
|   admin-user-pages, admin-settlements).
| - The ops pages are not admin.* routes and never carry admin-requests;
|   they keep throttle:ops-pages (asserted in HorizonAccessTest).
| - Fix round 1 (10b), K6/T3: the sweep also goes by URI, so every route
|   under admin/ (Fortify's sign-in, challenge, sign-out and 2FA management
|   routes included, whatever their names) carries one of those limiters.
|   ADMIN_LIMITER_EXEMPT names any justified exception; it is empty. No
|   route carries the same limiter twice (each copy would count every hit).
*/

const ADMIN_LIMITER_EXEMPT = [];

const API_LIMITER_EXEMPT = ['api.v1.webhooks.store', 'api.v1.auth.otp.request', 'api.v1.auth.otp.verify'];

const ADMIN_STRICTER_LIMITERS = [
    'throttle:admin-requests', 'throttle:admin-login', 'throttle:admin-two-factor', 'throttle:admin-confirm-password',
    'throttle:admin-id-images', 'throttle:admin-work-photos', 'throttle:admin-user-pages', 'throttle:admin-settlements',
];

/**
 * @return list<LaravelRoute>
 */
function coverageRoutes(callable $filter): array
{
    return array_values(array_filter(app('router')->getRoutes()->getRoutes(), $filter));
}

function routeLabel(LaravelRoute $route): string
{
    return implode('|', $route->methods()).' '.$route->uri().' ('.($route->getName() ?? 'unnamed').')';
}

it('finds the API routes it sweeps', function () {
    expect(coverageRoutes(fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/v1/')))->not->toHaveCount(0);
});

it('puts a limiter on every api/v1 route except signed URLs, the webhook and the OTP routes', function () {
    $missing = [];

    foreach (coverageRoutes(fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/v1/') || $r->uri() === 'api/broadcasting/auth') as $route) {
        $middleware = $route->gatherMiddleware();

        if (in_array('signed', $middleware, true) || in_array($route->getName(), API_LIMITER_EXEMPT, true)) {
            continue;
        }

        if (array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')) === []) {
            $missing[] = routeLabel($route);
        }
    }

    expect($missing)->toBe([]);
});

it('keeps the signed-URL routes and the webhook on their own limiters', function () {
    foreach (['applications.photos.show', 'tasks.work-photos.show', 'tasks.messages.image', 'disputes.evidence.show', 'webhooks.store'] as $name) {
        $middleware = app('router')->getRoutes()->getByName("api.v1.{$name}")->gatherMiddleware();

        expect(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->not->toBe([], $name);
    }
});

it('puts admin-requests or a stricter limiter on every admin.* route', function () {
    $routes = coverageRoutes(fn (LaravelRoute $r) => str_starts_with((string) $r->getName(), 'admin.'));
    $missing = [];

    expect($routes)->not->toHaveCount(0);

    foreach ($routes as $route) {
        if (array_intersect($route->gatherMiddleware(), ADMIN_STRICTER_LIMITERS) === []) {
            $missing[] = routeLabel($route);
        }
    }

    expect($missing)->toBe([]);
});

it('puts admin-requests or a stricter limiter on every route under admin/, whatever its name', function () {
    $routes = coverageRoutes(fn (LaravelRoute $r) => $r->uri() === 'admin' || str_starts_with($r->uri(), 'admin/'));
    $missing = [];

    expect(array_filter($routes, fn (LaravelRoute $r) => ! str_starts_with((string) $r->getName(), 'admin.')))->not->toHaveCount(0);

    foreach ($routes as $route) {
        if (in_array($route->getName(), ADMIN_LIMITER_EXEMPT, true)) {
            continue;
        }

        if (array_intersect($route->gatherMiddleware(), ADMIN_STRICTER_LIMITERS) === []) {
            $missing[] = routeLabel($route);
        }
    }

    expect($missing)->toBe([]);
});

it('puts admin-requests on the Fortify 2FA management route :dataset', function (string $name) {
    expect(app('router')->getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:admin-requests');
})->with([
    'two-factor.login', 'password.confirm', 'password.confirmation', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
    'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes', 'logout',
]);

it('never puts the same limiter on a route twice', function () {
    $doubled = [];

    foreach (coverageRoutes(fn () => true) as $route) {
        $throttles = array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));

        if (count($throttles) !== count(array_unique($throttles))) {
            $doubled[] = routeLabel($route);
        }
    }

    expect($doubled)->toBe([]);
});

it('puts the admin-requests backstop on the console pages that have no limiter of their own (:dataset)', function (string $name) {
    expect(app('router')->getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:admin-requests');
})->with(['admin.dashboard', 'admin.verifications.index', 'admin.users.index', 'admin.ledger.index', 'admin.settings.update', 'admin.staff.store', 'admin.logs.index']);

it('never puts admin-requests on the ops pages (:dataset)', function (string $key) {
    expect((array) config($key))->not->toContain('throttle:admin-requests')->toContain('throttle:ops-pages');
})->with(['horizon.middleware', 'pulse.middleware']);

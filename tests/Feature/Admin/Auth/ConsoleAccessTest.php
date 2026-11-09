<?php

use App\Models\User;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;

/*
| Plan task 2: the admin guard is separate from the app (an app session or a
| Sanctum token never reaches /admin; a console session never reaches
| /api/v1), the console session ends after 30 minutes without a request
| (Q3), a deactivated staff member is signed out on their next request, and
| the sign-in form needs its CSRF token.
*/

it('sends an app user with a web session to the admin login page', function () {
    $user = User::factory()->tier2()->create();
    $this->actingAs($user, 'web');

    AF::assertRedirectsToLogin($this->get('/admin'));
});

it('sends a request with an app Sanctum token to the admin login page', function () {
    $user = User::factory()->tier2()->create();

    AF::assertRedirectsToLogin($this->withToken(AuthFixtures::token($user))->get('/admin'));
});

it('answers 401 on the API to a request that only has a console session', function () {
    $staff = AF::staff('owner');
    AF::actingAs($staff);
    app('auth')->forgetGuards();

    assertErrorShape($this->getJson('/api/v1/me'), 401, 'UNAUTHENTICATED');
});

it('keeps the console session through activity and ends it after 30 idle minutes', function () {
    $staff = AF::staff('admin');
    AF::signIn($staff)->assertRedirect('/admin');

    $this->travel(29)->minutes();
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');
    $this->travel(29)->minutes();
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');

    $this->travel(31)->minutes();
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();
});

it('signs out a staff member deactivated mid-session on their next request', function () {
    $staff = AF::staff('admin');
    AF::assertPage(AF::get($staff, '/admin'), 'Admin/Dashboard');

    $staff->forceFill(['active' => false])->save();

    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
});

it('ends the session on sign-out', function () {
    $staff = AF::staff('admin');
    AF::assertPage(AF::get($staff, '/admin'), 'Admin/Dashboard');

    app('auth')->forgetGuards();
    $this->post('/admin/logout')->assertRedirect(AF::LOGIN_URL);

    expect(AF::signedInId())->toBeNull();
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
});

it('asks the browser to encrypt the console history on every page, signed in or not', function () {
    expect(AF::page(AF::get(null, AF::LOGIN_URL))['encryptHistory'] ?? null)->toBeTrue()
        ->and(AF::page(AF::get(AF::staff('moderator'), '/admin'))['encryptHistory'] ?? null)->toBeTrue();
});

it('clears the browser history once, on the first page after the session ends (:dataset)', function (string $how) {
    $staff = AF::staff('admin');
    AF::signIn($staff)->assertRedirect('/admin');
    expect(AF::page(AF::get(null, '/admin'))['clearHistory'] ?? false)->toBeFalse();

    match ($how) {
        'sign-out' => (function () {
            app('auth')->forgetGuards();
            test()->post('/admin/logout')->assertRedirect(AF::LOGIN_URL);
        })(),
        'idle' => (function () {
            test()->travel(31)->minutes();
            AF::assertRedirectsToLogin(AF::get(null, '/admin'));
        })(),
        'deactivated' => (function () use ($staff) {
            $staff->forceFill(['active' => false])->save();
            AF::assertRedirectsToLogin(AF::get(null, '/admin'));
        })(),
    };

    expect(AF::page(AF::get(null, AF::LOGIN_URL))['clearHistory'] ?? null)->toBeTrue()
        ->and(AF::page(AF::get(null, AF::LOGIN_URL))['clearHistory'] ?? false)->toBeFalse();
})->with(['sign-out', 'idle', 'deactivated']);

it('refuses a sign-in POST without a CSRF token', function () {
    $staff = AF::staff('admin');
    $this->app['env'] = 'local';

    try {
        $response = $this->post(AF::LOGIN_URL, ['email' => $staff->email, 'password' => AF::PASSWORD]);
    } finally {
        $this->app['env'] = 'testing';
    }

    $response->assertStatus(419);
    expect(session('login.id'))->toBeNull();
});

it('shares only the name, role and abilities of the signed-in staff member', function () {
    $staff = AF::staff('moderator', attributes: ['name' => 'Mara Moderator']);

    $response = AF::get($staff, '/admin');
    $shared = AF::props($response)['auth']['staff'];

    expect(array_keys($shared))->toEqualCanonicalizing(['name', 'role', 'abilities'])
        ->and($shared['name'])->toBe('Mara Moderator')
        ->and($shared['role'])->toBe('moderator')
        ->and(AF::propsJson($response))->not->toContain($staff->email);
    AF::assertNoKeys($response, AF::SECRET_KEYS);
});

it('shares the abilities of each role exactly as the matrix says (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    $abilities = AF::props(AF::get($staff, '/admin'))['auth']['staff']['abilities'];

    expect($abilities)->toEqualCanonicalizing(AF::abilitiesOf($role));
})->with(AF::ROLES);

it('shares no staff member on the login page', function () {
    $props = AF::props($this->get(AF::LOGIN_URL));

    expect($props['auth']['staff'] ?? null)->toBeNull();
});

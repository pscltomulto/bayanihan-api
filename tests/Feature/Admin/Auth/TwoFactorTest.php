<?php

use App\Models\AdminUser;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 2, Q3: TOTP 2FA is mandatory for every role. A staff member
| without a confirmed secret reaches only the setup page, Fortify's 2FA
| endpoints (under /admin/user/...) and sign-out. 8 one-time recovery codes.
| A TOTP code is good once.
*/

function passwordStep(AdminUser $staff): void
{
    app('auth')->forgetGuards();
    test()->post(AF::LOGIN_URL, ['email' => $staff->email, 'password' => AF::PASSWORD])->assertRedirect('/admin/two-factor-challenge');
}

function challenge(array $body): TestResponse
{
    app('auth')->forgetGuards();

    return test()->from('/admin/two-factor-challenge')->post('/admin/two-factor-challenge', $body);
}

dataset('console pages', ['/admin', '/admin/verifications', '/admin/disputes', '/admin/reports', '/admin/users', '/admin/logs']);

it('refuses a wrong TOTP code and keeps the staff member signed out', function () {
    $staff = AF::staff('admin');
    passwordStep($staff);

    challenge(['code' => AF::wrongTotp($staff)])->assertRedirect('/admin/two-factor-challenge');

    expect(AF::signedInId())->toBeNull();
});

it('refuses a TOTP code that was already used', function () {
    $this->freezeSecond();
    $staff = AF::staff('admin');
    $code = AF::totp($staff);
    passwordStep($staff);
    challenge(['code' => $code])->assertRedirect('/admin');
    app('auth')->forgetGuards();
    $this->post('/admin/logout')->assertRedirect(AF::LOGIN_URL);

    passwordStep($staff);
    challenge(['code' => $code]);

    expect(AF::signedInId())->toBeNull();
});

it('accepts a recovery code once and replaces it', function () {
    $staff = AF::staff('admin');
    $codes = AF::recoveryCodes($staff);
    passwordStep($staff);

    challenge(['recovery_code' => $codes[0]])->assertRedirect('/admin');

    expect(AF::signedInId())->toBe($staff->id)
        ->and(AF::recoveryCodes($staff))->not->toContain($codes[0])
        ->and(AF::recoveryCodes($staff))->toHaveCount(8);

    app('auth')->forgetGuards();
    $this->post('/admin/logout');
    passwordStep($staff);
    challenge(['recovery_code' => $codes[0]]);

    expect(AF::signedInId())->toBeNull();
});

it('answers 429 to the sixth 2FA attempt in a minute', function () {
    $staff = AF::staff('admin');
    passwordStep($staff);

    foreach (range(1, 5) as $attempt) {
        expect(challenge(['code' => AF::wrongTotp($staff)])->status())->not->toBe(429, "attempt {$attempt}");
    }

    challenge(['code' => AF::totp($staff)])->assertStatus(429);
    expect(AF::signedInId())->toBeNull();
});

it('answers 429 to the 21st 2FA attempt in a day, even spread over minutes', function () {
    $staff = AF::staff('admin');
    passwordStep($staff);

    foreach (range(1, 20) as $attempt) {
        if ($attempt % 5 === 1 && $attempt > 1) {
            $this->travel(2)->minutes();
        }

        expect(challenge(['code' => AF::wrongTotp($staff)])->status())->not->toBe(429, "attempt {$attempt}");
    }

    $this->travel(2)->minutes();
    challenge(['code' => AF::totp($staff)])->assertStatus(429);
    expect(AF::signedInId())->toBeNull();
});

it('answers 429 to the sixth password confirmation in a minute', function () {
    $staff = AF::staff('admin', twoFactor: false);

    foreach (range(1, 5) as $attempt) {
        AF::actingAs($staff);
        expect(AF::post(null, '/admin/user/confirm-password', ['password' => 'wrong-'.$attempt], '/admin/user/confirm-password')->status())->not->toBe(429, "attempt {$attempt}");
    }

    AF::post(null, '/admin/user/confirm-password', ['password' => AF::PASSWORD], '/admin/user/confirm-password')->assertStatus(429);
    expect(session('auth.password_confirmed_at'))->toBeNull();
});

it('confirms the password through the throttled route', function () {
    $staff = AF::staff('admin', twoFactor: false);

    AF::post($staff, '/admin/user/confirm-password', ['password' => AF::PASSWORD], '/admin/user/confirm-password')->assertRedirect();

    expect(session('auth.password_confirmed_at'))->not->toBeNull()
        ->and(collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => $route->uri() === 'admin/user/confirm-password' && in_array('POST', $route->methods(), true))->count())->toBe(1);
});

it('redirects a staff member without 2FA from every console page to the setup page (:dataset)', function (string $uri) {
    $staff = AF::staff('owner', twoFactor: false);

    AF::assertRedirectsToSetup(AF::get($staff, $uri));
})->with('console pages');

it('redirects a staff member whose 2FA is enabled but not confirmed to the setup page (:dataset)', function (string $uri) {
    $staff = AF::staff('admin', twoFactor: false);
    AF::enableTwoFactor($staff, confirmed: false);

    AF::assertRedirectsToSetup(AF::get($staff, $uri));
})->with('console pages');

it('lets a staff member without 2FA open the setup page and sign out', function () {
    $staff = AF::staff('moderator', twoFactor: false);

    AF::assertPage(AF::get($staff, AF::SETUP_URL), 'Admin/Auth/TwoFactorSetup');

    app('auth')->forgetGuards();
    $this->post('/admin/logout')->assertRedirect(AF::LOGIN_URL);
    expect(AF::signedInId())->toBeNull();
});

it('enrols through the Fortify endpoints: secret, QR as inline SVG, 8 recovery codes, then confirm', function () {
    $staff = AF::staff('admin', twoFactor: false);
    AF::actingAs($staff);
    $this->withSession(['auth.password_confirmed_at' => time()]);

    app('auth')->forgetGuards();
    $this->post('/admin/user/two-factor-authentication')->assertRedirect();
    expect($staff->fresh()->two_factor_secret)->not->toBeNull()
        ->and($staff->fresh()->two_factor_confirmed_at)->toBeNull();

    app('auth')->forgetGuards();
    $qr = $this->getJson('/admin/user/two-factor-qr-code')->assertOk();
    expect($qr->json('svg'))->toStartWith('<svg');

    app('auth')->forgetGuards();
    expect($this->getJson('/admin/user/two-factor-recovery-codes')->assertOk()->json())->toHaveCount(8);

    app('auth')->forgetGuards();
    $this->post('/admin/user/confirmed-two-factor-authentication', ['code' => AF::totp($staff)])->assertRedirect();

    expect($staff->fresh()->two_factor_confirmed_at)->not->toBeNull();
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');
});

it('keeps 2FA unconfirmed when the confirm code is wrong', function () {
    $staff = AF::staff('admin', twoFactor: false);
    AF::enableTwoFactor($staff, confirmed: false);
    AF::actingAs($staff);

    app('auth')->forgetGuards();
    $this->post('/admin/user/confirmed-two-factor-authentication', ['code' => AF::wrongTotp($staff)]);

    expect($staff->fresh()->two_factor_confirmed_at)->toBeNull();
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));
});

it('never puts the TOTP secret or the recovery codes in a page once 2FA is confirmed', function () {
    $staff = AF::staff('owner');
    $secret = AF::secret($staff);
    $codes = AF::recoveryCodes($staff);

    $json = AF::propsJson(AF::get($staff, '/admin'));

    expect($json)->not->toContain($secret)
        ->and($json)->not->toContain('two_factor');

    foreach ($codes as $code) {
        expect($json)->not->toContain($code);
    }
});

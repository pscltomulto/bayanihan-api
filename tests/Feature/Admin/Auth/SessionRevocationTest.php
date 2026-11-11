<?php

use App\Models\AdminUser;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) E6: admin_users.session_version. A sign-in stores the
| staff member's version in the session; EnsureAdminActive signs out any
| session holding another one. A password change bumps it and keeps the
| session that made the change; the owner's password reset and 2FA reset
| bump it, so every session of that staff member ends on its next request.
*/

const REVOKE_NEW_PASSWORD = 'Bagong-Password-Para-Sa-2027';

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    $this->admin = AF::staff('admin');
    AF::confirmPassword();
});

function revokeSignedInAs(AdminUser $staff): void
{
    AF::signOut();
    AF::signIn($staff)->assertRedirect('/admin');
    expect(session('admin.session_version'))->toBe($staff->fresh()->session_version);
}

function revokeChangePassword(): void
{
    AF::post(null, '/admin/password/change', ['current_password' => AF::PASSWORD, 'password' => REVOKE_NEW_PASSWORD, 'password_confirmation' => REVOKE_NEW_PASSWORD], '/admin/password/change')
        ->assertRedirect('/admin');
}

it('starts every staff member at session version 0 and stores it in the session at sign-in', function () {
    expect($this->admin->session_version)->toBe(0);

    revokeSignedInAs($this->admin);

    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');
});

it('signs out the staff member\'s other sessions after a 2FA reset, and sends them to setup after signing in again', function () {
    revokeSignedInAs($this->admin);
    $stale = session('admin.session_version');

    AF::assertFlashSuccess(AF::post($this->owner, "/admin/staff/{$this->admin->id}/reset-two-factor", ['reason' => 'Lost phone'], '/admin/staff'));

    expect($this->admin->fresh()->session_version)->toBe($stale + 1);
    AF::actingAs($this->admin);
    session()->put('admin.session_version', $stale);
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();

    AF::signIn($this->admin)->assertRedirect('/admin');
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));
});

it('signs out the staff member\'s sessions after an owner password reset', function () {
    revokeSignedInAs($this->admin);
    $stale = session('admin.session_version');

    AF::post($this->owner, "/admin/staff/{$this->admin->id}/password", ['reason' => 'Forgot password'], "/admin/staff/{$this->admin->id}")->assertRedirect();

    expect($this->admin->fresh()->session_version)->toBe($stale + 1);
    AF::actingAs($this->admin);
    session()->put('admin.session_version', $stale);
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();
});

it('keeps the session that changed the password and signs out the others', function () {
    revokeSignedInAs($this->admin);
    $stale = session('admin.session_version');

    revokeChangePassword();

    expect($this->admin->fresh()->session_version)->toBe($stale + 1)
        ->and(session('admin.session_version'))->toBe($stale + 1);
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');

    session()->put('admin.session_version', $stale);
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();
});

it('leaves other staff members\' sessions alone', function () {
    AF::assertFlashSuccess(AF::post($this->owner, "/admin/staff/{$this->admin->id}/reset-two-factor", ['reason' => 'Lost phone'], '/admin/staff'));

    expect($this->owner->fresh()->session_version)->toBe(0);
    AF::assertPage(AF::get($this->owner, '/admin'), 'Admin/Dashboard');
});

it('signs out a session left idle across a deactivation and reactivation', function () {
    revokeSignedInAs($this->admin);
    $stale = session('admin.session_version');

    AF::assertFlashSuccess(AF::post($this->owner, "/admin/staff/{$this->admin->id}/deactivate", ['reason' => 'Left the team'], '/admin/staff'));
    AF::assertFlashSuccess(AF::post($this->owner, "/admin/staff/{$this->admin->id}/reactivate", ['reason' => 'Rejoined the team'], '/admin/staff'));

    expect($this->admin->fresh())->active->toBeTrue()->session_version->toBe($stale + 1);
    AF::actingAs($this->admin);
    session()->put('admin.session_version', $stale);
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();
});

it('signs out an owner who resets their own 2FA, and sends them to setup after signing in again', function () {
    revokeSignedInAs($this->owner);
    AF::confirmPassword();

    AF::post(null, "/admin/staff/{$this->owner->id}/reset-two-factor", ['reason' => 'New phone'], "/admin/staff/{$this->owner->id}")
        ->assertRedirect("/admin/staff/{$this->owner->id}")
        ->assertSessionHas('flash.success', "{$this->owner->name} is signed out and sets up two-factor authentication again after signing in again.");

    expect($this->owner->fresh())->session_version->toBe(1)->two_factor_confirmed_at->toBeNull();
    AF::assertRedirectsToLogin(AF::get(null, '/admin'));
    expect(AF::signedInId())->toBeNull();

    AF::signIn($this->owner)->assertRedirect('/admin');
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));
});

<?php

use App\Models\AdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Q4 (lead decision for plan task 16): no self-service reset; the owner sets a
| new temporary password for another staff member.
|
|   POST /admin/staff/{id}/password {reason} → a new temporary password
|        (≥ 12 characters, stored only as a hash) on the next page's
|        props.flash.temporary_password, shown that once; password_changed_at
|        null, so the next sign-in forces a change; one staff_password_reset
|        log on the staff member that never carries the password.
| Refusals: admin and moderator 403; the owner's own row 403
| ADMIN_SELF_ACTION (their own password goes through /admin/password/change).
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    $this->admin = AF::staff('admin');
    AF::confirmPassword();
});

function staffPasswordReset(?AdminUser $staff, AdminUser $target, array $body = ['reason' => 'Forgot the password']): TestResponse
{
    return AF::post($staff, "/admin/staff/{$target->id}/password", $body, "/admin/staff/{$target->id}");
}

it('sets a new temporary password shown once, hashed, and logs it without the password', function () {
    $response = staffPasswordReset($this->owner, $this->admin);

    $response->assertRedirect("/admin/staff/{$this->admin->id}");
    $response->assertSessionHasNoErrors();
    $props = AF::props(AF::get(null, (string) $response->headers->get('Location')));
    $password = $props['flash']['temporary_password'] ?? null;
    expect($password)->toBeString()
        ->and($props['flash']['success'] ?? null)->toBeString()->not->toBe('');

    $admin = $this->admin->fresh();
    expect(strlen($password))->toBeGreaterThanOrEqual(12)
        ->and($admin->password)->not->toBe($password)
        ->and(Hash::check($password, $admin->password))->toBeTrue()
        ->and(Hash::check(AF::PASSWORD, $admin->password))->toBeFalse()
        ->and($admin->password_changed_at)->toBeNull()
        ->and($admin->two_factor_confirmed_at)->not->toBeNull()
        ->and(AF::writes('staff_password_reset'))->toBe(1)
        ->and(json_encode(DB::table('admin_logs')->get()))->not->toContain($password);

    foreach (["/admin/staff/{$this->admin->id}", '/admin/staff', '/admin/logs'] as $uri) {
        expect(AF::propsJson(AF::get($this->owner, $uri)))->not->toContain($password);
    }
});

it('writes one log with no before or after', function () {
    staffPasswordReset($this->owner, $this->admin)->assertRedirect();

    $log = AF::assertLogged($this->owner, 'staff_password_reset', $this->admin);
    expect($log->before)->toBeNull()
        ->and($log->after)->toBeNull();
});

it('makes the staff member change the temporary password at their next sign-in', function () {
    $response = staffPasswordReset($this->owner, $this->admin);
    $password = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash']['temporary_password'];
    AF::signOut();

    $this->post(AF::LOGIN_URL, ['email' => $this->admin->email, 'password' => AF::PASSWORD])->assertSessionHasErrors('email');
    app('auth')->forgetGuards();
    AF::signIn($this->admin, $password)->assertRedirect('/admin');
    AF::get(null, '/admin')->assertRedirect('/admin/password/change');
    AF::get(null, '/admin/users')->assertRedirect('/admin/password/change');

    $new = 'Bagong-Password-Para-Sa-2027';
    AF::post(null, '/admin/password/change', ['current_password' => $password, 'password' => $new, 'password_confirmation' => $new], '/admin/password/change')->assertRedirect();

    expect($this->admin->fresh()->password_changed_at)->not->toBeNull();
    AF::assertPage(AF::get(null, '/admin'), 'Admin/Dashboard');
});

it('refuses the owner resetting their own password here with ADMIN_SELF_ACTION', function () {
    $before = AF::stateWith('admin_users');

    AF::assertSelfRefused(staffPasswordReset($this->owner, $this->owner));

    expect(AF::stateWith('admin_users'))->toBe($before);
});

it('refuses admins and moderators with 403 (:dataset)', function (string $role) {
    $staff = AF::staff($role);
    $before = AF::stateWith('admin_users');

    AF::assertForbidden(staffPasswordReset($staff, $this->admin));

    expect(AF::stateWith('admin_users'))->toBe($before);
})->with(['admin', 'moderator']);

it('needs a reason', function () {
    $before = AF::stateWith('admin_users');

    staffPasswordReset($this->owner, $this->admin, ['reason' => ''])->assertSessionHasErrors('reason');

    expect(AF::stateWith('admin_users'))->toBe($before);
});

it('rolls back the new password and the log when the request fails after the log write', function () {
    $before = AF::stateWith('admin_users');
    AF::failAfterLog();

    staffPasswordReset($this->owner, $this->admin)->assertStatus(500);

    expect(AF::stateWith('admin_users'))->toBe($before)
        ->and(Hash::check(AF::PASSWORD, $this->admin->fresh()->password))->toBeTrue();
});

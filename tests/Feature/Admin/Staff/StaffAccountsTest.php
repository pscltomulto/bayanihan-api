<?php

use App\Models\AdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Plan task 16, Q4, Q23: staff accounts (ability staff.manage: owner only;
| admin and moderator get the 403 Admin/Error page).
|
| Contract assumed (staff are addressed by their numeric id, on these
| owner-only pages only; every write takes a reason):
|   GET  /admin/staff                       Admin/Staff/Index, props.staff [{id, name, email, role, active, linked_user, …}]
|   GET  /admin/staff/{id}                  Admin/Staff/Edit, props.member
|   POST /admin/staff                       {name, email, role, linked_user (user ulid, optional)} → a staff
|                                           member with a temporary password, password_changed_at null and
|                                           no 2FA; the next page carries props.flash.temporary_password
|                                           (≥ 12 characters), shown that once only. Log staff_create on the
|                                           new staff member (morph alias admin_user).
|   PUT  /admin/staff/{id}                  {role} and/or {linked_user: ulid|null}; a role change logs
|                                           role_change with before/after {role}; one log per request.
|   POST /admin/staff/{id}/deactivate       active false, staff_deactivate; signed out on their next request
|   POST /admin/staff/{id}/reactivate       active true, one log
|   POST /admin/staff/{id}/reset-two-factor 2FA secret, recovery codes and confirmation cleared,
|                                           staff_two_factor_reset; their next request goes to setup
|   GET  /admin/password/change             Admin/Auth/ChangePassword
|   POST /admin/password/change             {current_password, password (≥ 12), password_confirmation}
|   While password_changed_at is null every console page (the 2FA setup page included) redirects
|   to /admin/password/change; after the change the 2FA setup comes next.
| Refusals: the last active owner can't be deactivated or demoted (409
| LAST_OWNER); an owner changing their own role → 403 ADMIN_SELF_ACTION; an
| app account links to at most one staff member (validation error on linked_user).
*/

const STAFF_CHANGE_URL = '/admin/password/change';

const STAFF_NEW_PASSWORD = 'Bagong-Password-Para-Sa-2027';

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    AF::confirmPassword();
});

function staffSend(?AdminUser $staff, string $method, string $uri, array $body = []): TestResponse
{
    return AF::send($staff, $method, $uri, $body + ['reason' => 'Pilot staffing'], '/admin/staff');
}

function staffCreate(?AdminUser $owner, array $body = []): TestResponse
{
    return staffSend($owner, 'POST', '/admin/staff', $body + ['name' => 'Lito Ramos', 'email' => 'lito@bayanihan.test', 'role' => 'admin']);
}

function staffState(): array
{
    return AF::stateWith('admin_users');
}

/**
 * Create a staff member as the owner and read the temporary password off the next page.
 *
 * @return array{0: AdminUser, 1: string}
 */
function staffCreated(AdminUser $owner, array $body = []): array
{
    $response = staffCreate($owner, $body);
    $response->assertRedirect();
    $response->assertSessionHasNoErrors();
    $password = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash']['temporary_password'] ?? null;
    expect($password)->toBeString();

    return [AdminUser::query()->where('email', $body['email'] ?? 'lito@bayanihan.test')->sole(), $password];
}

// --- create and first sign-in -----------------------------------------------------------

it('creates a staff member with a temporary password shown once, no 2FA, and one log', function () {
    [$staff, $password] = staffCreated($this->owner);

    expect($staff->role->value)->toBe('admin')
        ->and($staff->name)->toBe('Lito Ramos')
        ->and($staff->active)->toBeTrue()
        ->and($staff->password_changed_at)->toBeNull()
        ->and($staff->two_factor_secret)->toBeNull()
        ->and($staff->two_factor_confirmed_at)->toBeNull()
        ->and(strlen($password))->toBeGreaterThanOrEqual(12)
        ->and(Hash::check($password, $staff->password))->toBeTrue();
    AF::assertLogged($this->owner, 'staff_create', $staff, null, ['role' => 'admin']);

    foreach (['/admin/staff', "/admin/staff/{$staff->id}"] as $uri) {
        expect(AF::propsJson(AF::get($this->owner, $uri)))->not->toContain($password);
    }
});

it('makes the new staff member change the password before anything else, then enrol 2FA', function () {
    [$staff, $password] = staffCreated($this->owner);
    AF::signOut();

    AF::signIn($staff, $password)->assertRedirect('/admin');
    AF::get(null, '/admin')->assertRedirect(STAFF_CHANGE_URL);
    AF::get(null, AF::SETUP_URL)->assertRedirect(STAFF_CHANGE_URL);
    AF::post(null, '/admin/users/'.T::poster(0)->ulid.'/warn', ['message' => 'Please keep it polite.'])->assertRedirect(STAFF_CHANGE_URL);
    AF::assertPage(AF::get(null, STAFF_CHANGE_URL), 'Admin/Auth/ChangePassword');

    AF::post(null, STAFF_CHANGE_URL, ['current_password' => $password, 'password' => STAFF_NEW_PASSWORD, 'password_confirmation' => STAFF_NEW_PASSWORD], STAFF_CHANGE_URL)->assertRedirect();

    $staff = $staff->fresh();
    expect($staff->password_changed_at)->not->toBeNull()
        ->and(Hash::check(STAFF_NEW_PASSWORD, $staff->password))->toBeTrue()
        ->and(Hash::check($password, $staff->password))->toBeFalse();
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));
    AF::assertPage(AF::get(null, AF::SETUP_URL), 'Admin/Auth/TwoFactorSetup');
});

it('refuses a weak or mismatched new password and a wrong current one (:dataset)', function (array $body, string $field) {
    [$staff, $password] = staffCreated($this->owner);
    AF::signOut();
    AF::signIn($staff, $password)->assertRedirect('/admin');

    AF::post(null, STAFF_CHANGE_URL, $body + ['current_password' => $password, 'password' => STAFF_NEW_PASSWORD, 'password_confirmation' => STAFF_NEW_PASSWORD], STAFF_CHANGE_URL)
        ->assertSessionHasErrors($field);

    expect($staff->fresh()->password_changed_at)->toBeNull();
})->with([
    'under 12 characters' => [['password' => 'Maikli-123', 'password_confirmation' => 'Maikli-123'], 'password'],
    'confirmation differs' => [['password_confirmation' => 'Iba-Ang-Password-2027'], 'password'],
    'wrong current password' => [['current_password' => 'not-the-temporary-one'], 'current_password'],
]);

it('refuses the temporary password as the new one', function () {
    [$staff, $password] = staffCreated($this->owner);
    AF::signOut();
    AF::signIn($staff, $password)->assertRedirect('/admin');

    AF::post(null, STAFF_CHANGE_URL, ['current_password' => $password, 'password' => $password, 'password_confirmation' => $password], STAFF_CHANGE_URL)
        ->assertSessionHasErrors('password');

    expect($staff->fresh()->password_changed_at)->toBeNull();
});

it('validates a new staff member (:dataset)', function (Closure $body, string $field) {
    $before = staffState();

    staffCreate($this->owner, $body())->assertSessionHasErrors($field);

    expect(staffState())->toBe($before);
})->with([
    'email taken' => [fn () => ['email' => test()->owner->email], 'email'],
    'not an email' => [fn () => ['email' => 'lito-at-bayanihan'], 'email'],
    'unknown role' => [fn () => ['role' => 'superadmin'], 'role'],
    'no name' => [fn () => ['name' => ''], 'name'],
    'unknown app account' => [fn () => ['linked_user' => '01JAAAAAAAAAAAAAAAAAAAAAAA'], 'linked_user'],
]);

// --- linked accounts ----------------------------------------------------------------------

it('links an app account to one staff member only, and unlinks it', function () {
    $user = T::poster(0);
    $admin = AF::staff('admin');

    AF::assertFlashSuccess(staffSend($this->owner, 'PUT', "/admin/staff/{$admin->id}", ['linked_user' => $user->ulid]));
    expect($admin->fresh()->linked_user_id)->toBe($user->id)
        ->and(AF::writes())->toBe(1);

    $before = staffState();
    staffCreate($this->owner, ['email' => 'mara@bayanihan.test', 'linked_user' => $user->ulid])->assertSessionHasErrors('linked_user');
    staffSend($this->owner, 'PUT', "/admin/staff/{$this->owner->id}", ['linked_user' => $user->ulid])->assertSessionHasErrors('linked_user');
    expect(staffState())->toBe($before);

    AF::assertFlashSuccess(staffSend($this->owner, 'PUT', "/admin/staff/{$admin->id}", ['linked_user' => null]));
    expect($admin->fresh()->linked_user_id)->toBeNull()
        ->and(AF::writes())->toBe(2);
});

// --- role, deactivate, reset 2FA ------------------------------------------------------------

it('changes a role, logged before and after, and the new role applies on the next request', function () {
    $admin = AF::staff('admin');
    AF::get($admin, '/admin/ledger')->assertOk();

    AF::assertFlashSuccess(staffSend($this->owner, 'PUT', "/admin/staff/{$admin->id}", ['role' => 'moderator']));

    expect($admin->fresh()->role->value)->toBe('moderator');
    AF::assertLogged($this->owner, 'role_change', $admin, ['role' => 'admin'], ['role' => 'moderator']);
    AF::assertForbidden(AF::get($admin, '/admin/ledger'));
});

it('refuses an owner changing their own role, even with another owner', function () {
    AF::staff('owner');
    $before = staffState();

    AF::assertSelfRefused(staffSend($this->owner, 'PUT', "/admin/staff/{$this->owner->id}", ['role' => 'admin']));

    expect(staffState())->toBe($before);
});

it('lets one owner demote or deactivate another while an active owner remains', function () {
    $other = AF::staff('owner');

    AF::assertFlashSuccess(staffSend($this->owner, 'PUT', "/admin/staff/{$other->id}", ['role' => 'admin']));
    AF::assertFlashSuccess(staffSend($this->owner, 'POST', "/admin/staff/{$other->id}/deactivate"));

    expect($other->fresh()->role->value)->toBe('admin')
        ->and($other->fresh()->active)->toBeFalse();
});

it('refuses to deactivate the last active owner with LAST_OWNER (:dataset)', function (bool $inactiveOwner) {
    if ($inactiveOwner) {
        AF::staff('owner', active: false);
    }
    $before = staffState();

    AF::assertFlashError(staffSend($this->owner, 'POST', "/admin/staff/{$this->owner->id}/deactivate"), 'LAST_OWNER');

    expect(staffState())->toBe($before)
        ->and($this->owner->fresh()->active)->toBeTrue();
})->with(['sole owner' => false, 'the other owner inactive' => true]);

it('deactivates a staff member, who is signed out on their next request, and reactivates them', function () {
    $admin = AF::staff('admin');
    AF::get($admin, '/admin')->assertOk();

    AF::assertFlashSuccess(staffSend($this->owner, 'POST', "/admin/staff/{$admin->id}/deactivate"));

    expect($admin->fresh()->active)->toBeFalse();
    AF::assertLogged($this->owner, 'staff_deactivate', $admin, ['active' => true], ['active' => false]);
    AF::assertRedirectsToLogin(AF::get($admin, '/admin'));
    expect(AF::signedInId())->toBeNull();

    AF::confirmPassword();
    AF::assertFlashSuccess(staffSend($this->owner, 'POST', "/admin/staff/{$admin->id}/reactivate"));
    expect($admin->fresh()->active)->toBeTrue()
        ->and(AF::writes())->toBe(2);
    AF::signOut();
    AF::signIn($admin)->assertRedirect('/admin');
});

it('resets a staff member\'s 2FA, signing them out on their next request and sending them to setup after they sign in again', function () {
    $admin = AF::staff('admin');

    AF::assertFlashSuccess(staffSend($this->owner, 'POST', "/admin/staff/{$admin->id}/reset-two-factor"));

    $admin = $admin->fresh();
    expect($admin->two_factor_secret)->toBeNull()
        ->and($admin->two_factor_recovery_codes)->toBeNull()
        ->and($admin->two_factor_confirmed_at)->toBeNull();
    AF::assertLogged($this->owner, 'staff_two_factor_reset', $admin);
    AF::assertRedirectsToLogin(AF::get($admin, '/admin'));
    AF::signIn($admin)->assertRedirect('/admin');
    AF::assertRedirectsToSetup(AF::get(null, '/admin'));
});

// --- pages and roles --------------------------------------------------------------------------

it('lists staff for the owner without any secret', function () {
    $admin = AF::staff('admin', linked: T::poster(0));

    $index = AF::get($this->owner, '/admin/staff');
    $edit = AF::get(null, "/admin/staff/{$admin->id}");

    AF::assertPage($index, 'Admin/Staff/Index');
    AF::assertPage($edit, 'Admin/Staff/Edit');
    expect(collect(AF::listOf(AF::props($index), 'staff'))->pluck('email')->all())->toContain($admin->email, $this->owner->email);

    foreach ([$index, $edit] as $page) {
        AF::assertNoKeys($page, AF::SECRET_KEYS);
        expect(AF::propsJson($page))->not->toContain(AF::secret($admin));
    }
});

it('refuses admins and moderators every staff page and action with 403 (:dataset)', function (string $role) {
    $staff = AF::staff($role);
    $target = AF::staff('moderator');
    $before = staffState();

    AF::assertForbidden(AF::get($staff, '/admin/staff'));
    AF::assertForbidden(AF::get($staff, "/admin/staff/{$target->id}"));
    AF::assertForbidden(staffCreate($staff));
    AF::assertForbidden(staffSend($staff, 'PUT', "/admin/staff/{$target->id}", ['role' => 'admin']));
    AF::assertForbidden(staffSend($staff, 'POST', "/admin/staff/{$target->id}/deactivate"));
    AF::assertForbidden(staffSend($staff, 'POST', "/admin/staff/{$target->id}/reset-two-factor"));

    expect(staffState())->toBe($before);
})->with(['admin', 'moderator']);

it('switches the adjustment approval rule on once a second admin has 2FA and a password of their own', function () {
    $user = T::poster(7000);
    $adjust = fn (string $key) => AF::post($this->owner, '/admin/adjustments', ['user' => $user->ulid, 'amount' => -1500, 'reason' => 'Duplicate cash-in', 'idempotency_key' => $key], '/admin/adjustments/create');

    AF::assertFlashSuccess($adjust('staff-rule-1'));
    expect(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(0);

    [$admin] = staffCreated($this->owner, ['email' => 'mara@bayanihan.test']);
    AF::assertFlashSuccess($adjust('staff-rule-2'));
    expect(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(0);

    AF::enableTwoFactor($admin);
    AF::assertFlashSuccess($adjust('staff-rule-3'));
    expect(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(0);

    $admin->forceFill(['password_changed_at' => now()])->save();
    AF::assertFlashSuccess($adjust('staff-rule-4'));
    expect(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(1);
});

it('rolls back the change and the log when the request fails after the log write', function () {
    $admin = AF::staff('admin');
    $before = staffState();
    AF::failAfterLog();

    staffSend($this->owner, 'POST', "/admin/staff/{$admin->id}/deactivate")->assertStatus(500);

    expect(staffState())->toBe($before);
});

it('writes nothing for an owner without 2FA or an inactive one', function () {
    $admin = AF::staff('admin');
    $setupPending = AF::staff('owner', twoFactor: false);
    $inactive = AF::staff('owner', active: false);
    $before = staffState();

    AF::assertRedirectsToSetup(staffSend($setupPending, 'POST', "/admin/staff/{$admin->id}/deactivate"));
    AF::assertRedirectsToLogin(staffSend($inactive, 'POST', "/admin/staff/{$admin->id}/deactivate"));

    expect(staffState())->toBe($before);
});

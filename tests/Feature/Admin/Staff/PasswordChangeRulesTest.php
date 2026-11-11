<?php

use App\Models\AdminUser;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) F1: a staff member's own new password is 12 to 72
| characters and not their e-mail address (any case, surrounding spaces
| ignored); a change writes one staff_password_change log on their own row
| with no password in it. staff_create logs the new member's e-mail.
*/

const OWN_CHANGE_URL = '/admin/password/change';

const OWN_NEW_PASSWORD = 'Bagong-Password-Para-Sa-2027';

beforeEach(function () {
    R::boot();
    $this->admin = AF::staff('admin', attributes: ['email' => 'lito.ramos.dgte@bayanihan.test']);
    AF::actingAs($this->admin);
});

function ownChange(string $password): TestResponse
{
    return AF::post(null, OWN_CHANGE_URL, ['current_password' => AF::PASSWORD, 'password' => $password, 'password_confirmation' => $password], OWN_CHANGE_URL);
}

it('refuses the e-mail address as the new password (:dataset)', function (string $password) {
    $hash = $this->admin->password;

    ownChange($password)->assertSessionHasErrors('password');

    expect($this->admin->fresh()->password)->toBe($hash);
    AF::assertNotLogged();
})->with([
    'same' => ['lito.ramos.dgte@bayanihan.test'],
    'other case' => ['Lito.Ramos.DGTE@Bayanihan.test'],
]);

it('refuses a new password under 12 characters', function () {
    ownChange('Maikli-1234')->assertSessionHasErrors('password');

    AF::assertNotLogged();
});

it('logs one staff_password_change on the staff member\'s own row, with no password in it', function () {
    ownChange(OWN_NEW_PASSWORD)->assertRedirect('/admin');

    $log = AF::assertLogged($this->admin, 'staff_password_change', $this->admin);
    expect(json_encode([$log->before, $log->after, $log->reason]))->not->toContain(OWN_NEW_PASSWORD)
        ->not->toContain(AF::PASSWORD);
});

it('logs the new staff member\'s e-mail on staff_create', function () {
    $owner = AF::staff('owner');
    AF::confirmPassword();

    AF::send($owner, 'POST', '/admin/staff', ['name' => 'Nena Cruz', 'email' => 'nena@bayanihan.test', 'role' => 'moderator', 'reason' => 'Pilot staffing'], '/admin/staff')
        ->assertRedirect();

    AF::assertLogged($owner, 'staff_create', AdminUser::query()->where('email', 'nena@bayanihan.test')->sole(), null, ['email' => 'nena@bayanihan.test', 'role' => 'moderator']);
});

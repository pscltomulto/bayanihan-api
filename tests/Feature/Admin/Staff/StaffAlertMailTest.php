<?php

use App\Mail\StaffAccountChanged;
use App\Models\AdminUser;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) E11: a new staff account, a role change to owner, linking
| or unlinking another member's app account, an owner password reset and a
| 2FA reset each queue one StaffAccountChanged mail to every active owner
| and to the staff member changed (once each). The mail names the change,
| the member and who made it; it never carries a password or 2FA secret.
| Refused or no-op changes send nothing.
*/

beforeEach(function () {
    R::boot();
    Mail::fake();
    $this->owner = AF::staff('owner');
    $this->coOwner = AF::staff('owner');
    AF::staff('owner', active: false);
    $this->bystander = AF::staff('admin');
    $this->member = AF::staff('moderator');
    AF::confirmPassword();
});

function alertSend(AdminUser $owner, string $method, string $uri, array $body = []): TestResponse
{
    return AF::send($owner, $method, $uri, $body + ['reason' => 'Pilot staffing'], '/admin/staff');
}

/**
 * @return list<string> the addresses that got a mail, sorted
 */
function alertRecipients(): array
{
    return Mail::queued(StaffAccountChanged::class)
        ->flatMap(fn (StaffAccountChanged $mail) => array_map(fn (array $to) => $to['address'], $mail->to))
        ->sort()->values()->all();
}

function alertExpected(AdminUser ...$staff): array
{
    return collect($staff)->map(fn (AdminUser $s) => $s->email)->sort()->values()->all();
}

it('mails every active owner and the member on each watched change (:dataset)', function (string $change) {
    $response = match ($change) {
        'role to owner' => alertSend($this->owner, 'PUT', "/admin/staff/{$this->member->id}", ['role' => 'owner']),
        'link' => alertSend($this->owner, 'PUT', "/admin/staff/{$this->member->id}", ['linked_user' => T::poster(0)->ulid]),
        'password reset' => alertSend($this->owner, 'POST', "/admin/staff/{$this->member->id}/password"),
        '2FA reset' => alertSend($this->owner, 'POST', "/admin/staff/{$this->member->id}/reset-two-factor"),
    };

    $response->assertRedirect();
    $response->assertSessionHasNoErrors();
    expect(alertRecipients())->toBe(alertExpected($this->owner, $this->coOwner, $this->member));
    Mail::assertNothingSent();
})->with(['role to owner', 'link', 'password reset', '2FA reset']);

it('mails on an unlink of another member', function () {
    $member = AF::staff('moderator', linked: T::poster(0));

    alertSend($this->owner, 'PUT', "/admin/staff/{$member->id}", ['linked_user' => null])->assertSessionHasNoErrors();

    expect(alertRecipients())->toBe(alertExpected($this->owner, $this->coOwner, $member));
});

it('mails on a new staff account, to the owners and the new member', function () {
    alertSend($this->owner, 'POST', '/admin/staff', ['name' => 'Lito Ramos', 'email' => 'lito@bayanihan.test', 'role' => 'admin'])->assertSessionHasNoErrors();

    expect(alertRecipients())->toBe(collect([$this->owner->email, $this->coOwner->email, 'lito@bayanihan.test'])->sort()->values()->all());
});

it('mails an owner who is the member once', function () {
    alertSend($this->owner, 'POST', "/admin/staff/{$this->coOwner->id}/reset-two-factor")->assertSessionHasNoErrors();

    expect(alertRecipients())->toBe(alertExpected($this->owner, $this->coOwner));
});

it('carries no password or secret, only the change, the member and who made it', function () {
    $response = alertSend($this->owner, 'POST', "/admin/staff/{$this->member->id}/password");
    $password = AF::props(AF::get(null, (string) $response->headers->get('Location')))['flash']['temporary_password'];

    $mail = Mail::queued(StaffAccountChanged::class)->first();
    $body = $mail->render();
    expect($body)->toContain('Password reset')->toContain($this->member->name)->toContain($this->owner->name)
        ->not->toContain($password)
        ->and(serialize($mail))->not->toContain($password);
});

it('sends nothing for changes it does not watch, no-ops or refusals', function () {
    alertSend($this->owner, 'PUT', "/admin/staff/{$this->member->id}", ['role' => 'admin'])->assertSessionHasNoErrors();
    alertSend($this->owner, 'PUT', "/admin/staff/{$this->bystander->id}", ['role' => 'admin']);
    alertSend($this->owner, 'POST', "/admin/staff/{$this->member->id}/deactivate");
    alertSend($this->owner, 'PUT', "/admin/staff/{$this->owner->id}", ['linked_user' => T::poster(0)->ulid]);
    alertSend($this->owner, 'POST', "/admin/staff/{$this->owner->id}/password");

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('sends nothing when the change rolls back', function () {
    AF::failAfterLog();

    alertSend($this->owner, 'POST', "/admin/staff/{$this->member->id}/reset-two-factor")->assertStatus(500);

    Mail::assertNothingQueued();
});

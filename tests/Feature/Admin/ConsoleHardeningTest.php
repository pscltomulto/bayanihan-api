<?php

use Tests\Support\AdminFixtures as AF;
use Tests\Support\TrustFixtures as R;

/*
| Fix round 1 (8b) E9: no console response may be cached (the page showing a
| temporary password included); an owner's password reset lands on that
| staff member's page whatever page it was posted from; a temporary-password
| flash that does not decrypt shows no password instead of failing the page.
*/

beforeEach(function () {
    R::boot();
    $this->owner = AF::staff('owner');
    $this->admin = AF::staff('admin');
    AF::confirmPassword();
});

it('marks every console response no-store and private (:dataset)', function (string $page) {
    $response = match ($page) {
        'login' => AF::get(null, AF::LOGIN_URL),
        'dashboard' => AF::get($this->owner, '/admin'),
        'staff page' => AF::get($this->owner, "/admin/staff/{$this->admin->id}"),
        'redirect' => AF::post($this->owner, "/admin/staff/{$this->admin->id}/password", ['reason' => 'Forgot password'], '/admin'),
    };

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
})->with(['login', 'dashboard', 'staff page', 'redirect']);

it('marks the page showing the temporary password no-store', function () {
    $response = AF::post($this->owner, "/admin/staff/{$this->admin->id}/password", ['reason' => 'Forgot password'], '/admin');
    $page = AF::get(null, (string) $response->headers->get('Location'));

    expect(AF::props($page)['flash']['temporary_password'] ?? null)->toBeString()
        ->and((string) $page->headers->get('Cache-Control'))->toContain('no-store');
});

it('sends an owner password reset to that staff member\'s page, not back', function () {
    AF::post($this->owner, "/admin/staff/{$this->admin->id}/password", ['reason' => 'Forgot password'], '/admin')
        ->assertRedirect("/admin/staff/{$this->admin->id}");
});

it('shows no password, and no error, when the sealed flash does not decrypt', function () {
    AF::actingAs($this->owner);
    $this->withSession(['flash.temporary_password' => 'not-an-encrypted-payload']);

    $page = AF::get(null, "/admin/staff/{$this->admin->id}");

    $page->assertOk();
    expect(AF::props($page)['flash'])->not->toHaveKey('temporary_password');
});

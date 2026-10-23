<?php

use App\Models\AdminUser;
use Inertia\Testing\AssertableInertia;

it('renders the admin login page with Inertia', function () {
    $this->get('/admin/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/Auth/Login'));
});

it('redirects a guest from the admin root to the login page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('defines an admin session guard', function () {
    expect(config('auth.guards.admin.driver'))->toBe('session')
        ->and(config('auth.guards.admin.provider'))->toBe('admin_users');
});

it('backs the admin guard with the AdminUser model', function () {
    expect(config('auth.providers.admin_users.model'))->toBe(AdminUser::class);
});

it('keeps the admin guard provider separate from the app users provider', function () {
    expect(config('auth.guards.admin.provider'))->not->toBeNull()
        ->and(config('auth.guards.admin.provider'))->not->toBe(config('auth.guards.web.provider'))
        ->and(config('auth.providers.admin_users.model'))->not->toBe(config('auth.providers.users.model'));
});

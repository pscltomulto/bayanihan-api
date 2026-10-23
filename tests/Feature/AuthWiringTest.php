<?php

use Illuminate\Support\Facades\Route;

it('does not send non-admin guests to the admin login', function () {
    Route::middleware(['web', 'auth'])->get('/_test/protected', fn () => 'ok');

    $response = $this->get('/_test/protected');

    expect($response->isRedirect())->toBeFalse();
    expect($response->headers->get('Location'))->toBeNull();
    $response->assertStatus(401);
});

it('sends admin guests to the admin login', function () {
    $this->get('/admin')->assertRedirect(route('admin.login'));
});

it('requires a token on broadcasting auth', function () {
    assertErrorShape($this->postJson('/api/broadcasting/auth'), 401, 'UNAUTHENTICATED');
});

<?php

use App\Models\User;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
});

function pingMe(string $token): void
{
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$token])->assertOk();
}

it('stamps last_active_at on an authenticated request', function () {
    $this->freezeSecond();
    $user = User::factory()->create(['last_active_at' => now()->subHour()]);

    pingMe(AuthFixtures::token($user));

    expect($user->fresh()->last_active_at->equalTo(now()))->toBeTrue();
});

it('stamps last_active_at for a user who never had one', function () {
    $this->freezeSecond();
    $user = User::factory()->create(['last_active_at' => null]);

    pingMe(AuthFixtures::token($user));

    expect($user->fresh()->last_active_at?->equalTo(now()))->toBeTrue();
});

it('updates last_active_at at most once every 5 minutes', function () {
    $this->freezeSecond();
    $user = User::factory()->create(['last_active_at' => now()->subHour()]);
    $token = AuthFixtures::token($user);
    pingMe($token);
    $first = now()->copy();

    $this->travel(4)->minutes();
    pingMe($token);
    expect($user->fresh()->last_active_at->equalTo($first))->toBeTrue();

    $this->travel(2)->minutes(); // 6 minutes after the first stamp
    pingMe($token);
    expect($user->fresh()->last_active_at->equalTo(now()))->toBeTrue();
});

it('does not touch last_active_at for a guest request', function () {
    $user = User::factory()->create(['last_active_at' => now()->subHour()]);
    $before = $user->last_active_at;

    $this->getJson('/api/v1/me')->assertUnauthorized();

    expect($user->fresh()->last_active_at->equalTo($before))->toBeTrue();
});

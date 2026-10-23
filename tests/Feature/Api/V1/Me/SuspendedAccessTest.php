<?php

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('public');
    Storage::fake('private');
});

it('refuses every profile change from a suspended user with 403 ACCOUNT_SUSPENDED', function (string $method, string $uri, array $body) {
    $user = User::factory()->tier1()->create(['status' => UserStatus::Suspended, 'suspended_reason' => 'Repeated no-shows']);

    $response = $this->withToken(AuthFixtures::token($user))->json($method, $uri, $body);

    assertErrorShape($response, 403, 'ACCOUNT_SUSPENDED');
})->with([
    'PATCH /me' => fn () => ['PATCH', '/api/v1/me', ['bio' => 'New bio']],
    'POST /me/photo' => fn () => ['POST', '/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('me.jpg')]],
    'PUT /me/skills' => fn () => ['PUT', '/api/v1/me/skills', ['categories' => []]],
    'POST /me/verification' => fn () => ['POST', '/api/v1/me/verification', [
        'id_type' => 'philsys',
        'id_image' => UploadedFile::fake()->image('id.jpg'),
        'selfie' => UploadedFile::fake()->image('selfie.jpg'),
    ]],
]);

it('lets a suspended user use the read-only and session endpoints', function (string $method, string $uri, int $status) {
    $user = User::factory()->create(['status' => UserStatus::Suspended]);
    $other = User::factory()->create();

    $uri = str_replace('{other}', $other->ulid, $uri);

    $this->withToken(AuthFixtures::token($user))->json($method, $uri)->assertStatus($status);
})->with([
    'GET /me' => ['GET', '/api/v1/me', 200],
    'GET /me/verification' => ['GET', '/api/v1/me/verification', 200],
    'GET /users/{ulid}' => ['GET', '/api/v1/users/{other}', 200],
    'DELETE /auth/token' => ['DELETE', '/api/v1/auth/token', 204],
]);

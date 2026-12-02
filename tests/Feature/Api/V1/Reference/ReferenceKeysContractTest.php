<?php

use App\Models\User;
use Database\Seeders\BarangaySeeder;
use Database\Seeders\CategorySeeder;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthFixtures;

/*
| Run I1b task 1: every key the lists return is a key the writes and filters
| accept, so the app can build its pickers from the lists alone.
|
| - Barangay keys: PATCH /me {barangay} and GET /tasks?barangay=.
| - Category keys: PUT /me/skills, GET /tasks?category= and POST /tasks
|   {category}. POST /tasks is sent without a title so nothing is stored;
|   the key passes when the 422 names no category error (an unknown key is
|   shown to fail the same way).
*/

beforeEach(function () {
    AuthFixtures::boot();
    (new BarangaySeeder)->run();
    (new CategorySeeder)->run();
});

/**
 * @return list<string>
 */
function listedKeys(string $uri): array
{
    app('auth')->forgetGuards();

    return array_column(test()->withToken(AuthFixtures::token(User::factory()->create()))->getJson($uri)->assertOk()->json('data'), 'key');
}

function asUser(User $user): Closure
{
    app('auth')->forgetGuards();

    return fn (string $method, string $uri, array $body = [], array $headers = []) => test()->withToken(AuthFixtures::token($user))->json($method, $uri, $body, $headers);
}

function storeTaskWithoutTitle(User $user, string $category): TestResponse
{
    return asUser($user)('POST', '/api/v1/tasks', ['category' => $category], ['Idempotency-Key' => 'key-'.bin2hex(random_bytes(8))]);
}

it('accepts every listed barangay key in PATCH /me and the feed filter', function () {
    $keys = listedKeys('/api/v1/barangays');

    expect($keys)->toHaveCount(30);

    foreach ($keys as $key) {
        $user = User::factory()->create();

        asUser($user)('PATCH', '/api/v1/me', ['barangay' => $key])->assertOk()->assertJsonPath('data.barangay.key', $key);
        asUser($user)('GET', '/api/v1/tasks?barangay='.urlencode($key))->assertOk();
    }
});

it('accepts every listed category key in PUT /me/skills, the feed filter and POST /tasks', function () {
    $keys = listedKeys('/api/v1/categories');

    expect($keys)->toHaveCount(9);

    foreach (array_chunk($keys, 5) as $chunk) {
        asUser(User::factory()->create())('PUT', '/api/v1/me/skills', ['categories' => $chunk])->assertOk();
    }

    foreach ($keys as $key) {
        $user = User::factory()->tier1()->create();

        asUser($user)('GET', '/api/v1/tasks?category='.urlencode($key))->assertOk();

        $store = storeTaskWithoutTitle($user, $key);
        $store->assertStatus(422);
        expect(array_keys((array) $store->json('errors')))->toContain('title')->not->toContain('category');
    }
});

it('shows the POST /tasks probe does catch an unknown category key', function () {
    $store = storeTaskWithoutTitle(User::factory()->tier1()->create(), 'moving_help');

    expect(array_keys((array) $store->json('errors')))->toContain('category');
});

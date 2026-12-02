<?php

use App\Enums\UserStatus;
use App\Models\Barangay;
use App\Models\User;
use App\Services\Admin\ReferenceDataService;
use Database\Seeders\BarangaySeeder;
use Tests\Support\AdminFixtures;
use Tests\Support\AuthFixtures;

/*
| Run I1b task 1: GET /api/v1/barangays.
|
| Contract:
| - Signed-in only (Q1): guest 401 UNAUTHENTICATED, closed 403 ACCOUNT_CLOSED,
|   suspended 200.
| - The whole active list (Q2), each item exactly {key, name}, ordered by name.
| - Cache-Control private, no-cache and a weak ETag; a matching If-None-Match
|   answers 304 with no body (Q3). An admin edit changes the ETag.
*/

beforeEach(function () {
    AuthFixtures::boot();
    (new BarangaySeeder)->run();
});

function listBarangays(User $user, array $headers = [])
{
    app('auth')->forgetGuards();

    return test()->withToken(AuthFixtures::token($user))->getJson('/api/v1/barangays', $headers);
}

it('refuses a guest with 401 UNAUTHENTICATED', function () {
    assertErrorShape($this->getJson('/api/v1/barangays'), 401, 'UNAUTHENTICATED');
});

it('refuses a closed account with 403 ACCOUNT_CLOSED', function () {
    $user = User::factory()->create();
    $token = AuthFixtures::token($user);
    $user->forceFill(['status' => UserStatus::Closed])->save();

    assertErrorShape($this->withToken($token)->getJson('/api/v1/barangays'), 403, 'ACCOUNT_CLOSED');
});

it('lets a suspended user read the list', function () {
    listBarangays(User::factory()->create(['status' => UserStatus::Suspended]))->assertOk();
});

it('returns every active barangay as exactly key and name, ordered by name', function () {
    $response = listBarangays(User::factory()->create())->assertOk();

    $items = $response->json('data');
    $expected = Barangay::query()->where('active', true)->orderBy('name')->get()
        ->map(fn (Barangay $b) => ['key' => $b->key, 'name' => $b->name])->all();

    expect($items)->toHaveCount(30)->toBe($expected)
        ->and(array_keys($response->json()))->toBe(['data']);

    foreach ($items as $item) {
        expect(array_keys($item))->toBe(['key', 'name']);
    }

    expect(array_column($items, 'key'))->toContain('poblacion-1', 'candau-ay');
});

it('orders by name, not by insertion', function () {
    Barangay::factory()->create(['key' => 'aaa-last-inserted', 'name' => 'Aaa Last Inserted']);

    expect(listBarangays(User::factory()->create())->json('data.0.key'))->toBe('aaa-last-inserted');
});

it('leaves out a barangay deactivated through the console', function () {
    $staff = AdminFixtures::staff('owner');
    $piapi = Barangay::query()->where('key', 'piapi')->firstOrFail();

    app(ReferenceDataService::class)->updateBarangay($staff, $piapi, ['active' => false], 'Merged into another barangay');

    $keys = array_column(listBarangays(User::factory()->create())->json('data'), 'key');

    expect($keys)->not->toContain('piapi')->toHaveCount(29);
});

it('sends private no-cache and a weak ETag, and answers 304 to a matching If-None-Match', function () {
    $user = User::factory()->create();
    $first = listBarangays($user)->assertOk();

    $etag = (string) $first->headers->get('ETag');
    $cacheControl = (string) $first->headers->get('Cache-Control');

    expect($etag)->toStartWith('W/"')
        ->and($cacheControl)->toContain('private')->toContain('no-cache');

    $second = listBarangays($user, ['If-None-Match' => $etag]);

    $second->assertStatus(304);
    expect($second->getContent())->toBe('')
        ->and($second->headers->get('ETag'))->toBe($etag);

    listBarangays($user, ['If-None-Match' => 'W/"something-else"'])->assertOk();
});

it('changes the ETag after an admin edit', function () {
    $user = User::factory()->create();
    $before = listBarangays($user)->headers->get('ETag');

    $staff = AdminFixtures::staff('owner');
    app(ReferenceDataService::class)->updateBarangay($staff, Barangay::query()->where('key', 'talay')->firstOrFail(), ['name' => 'Talay Proper'], 'Official name');

    $after = listBarangays($user, ['If-None-Match' => (string) $before]);

    $after->assertOk();
    expect($after->headers->get('ETag'))->not->toBe($before)
        ->and(array_column($after->json('data'), 'name'))->toContain('Talay Proper');
});

it('lets the PWA send If-None-Match and read ETag across origins', function () {
    $server = [
        'HTTP_ORIGIN' => 'http://app.bayanihan.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'if-none-match',
    ];

    $preflight = $this->call('OPTIONS', '/api/v1/barangays', [], [], [], $server);
    $allowed = array_map(fn (string $h) => strtolower(trim($h)), explode(',', (string) $preflight->headers->get('Access-Control-Allow-Headers')));

    expect($allowed)->toContain('if-none-match');

    $user = User::factory()->create();
    $response = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/barangays', ['Origin' => 'http://app.bayanihan.test'])->assertOk();
    $exposed = array_map(fn (string $h) => strtolower(trim($h)), explode(',', (string) $response->headers->get('Access-Control-Expose-Headers')));

    expect($exposed)->toContain('etag');
});

<?php

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\Barangay;
use App\Models\User;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
});

function patchMe(User $user, array $body)
{
    return test()->withToken(AuthFixtures::token($user))->patchJson('/api/v1/me', $body);
}

it('updates display_name, bio, language and barangay and returns Me', function () {
    $barangay = Barangay::factory()->create(['key' => 'lamion', 'name' => 'Lamion']);
    $user = User::factory()->create();

    $response = patchMe($user, [
        'display_name' => 'Maria Santos',
        'bio' => 'Laundry and house cleaning.',
        'language' => 'en',
        'barangay' => 'lamion',
    ])->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS)
        ->and($response->json('data'))->toMatchArray([
            'display_name' => 'Maria Santos',
            'bio' => 'Laundry and house cleaning.',
            'language' => 'en',
            'barangay' => ['key' => 'lamion', 'name' => 'Lamion'],
        ]);

    $user->refresh();
    expect($user->display_name)->toBe('Maria Santos')
        ->and($user->bio)->toBe('Laundry and house cleaning.')
        ->and($user->language)->toBe(Language::En)
        ->and($user->barangay_id)->toBe($barangay->id);
});

it('updates only the fields that are sent', function () {
    $user = User::factory()->create(['display_name' => 'Maria', 'bio' => 'Old bio']);

    patchMe($user, ['bio' => 'New bio'])->assertOk();

    expect($user->fresh()->display_name)->toBe('Maria')
        ->and($user->fresh()->bio)->toBe('New bio');
});

it('raises a tier 0 user to tier 1 when name, photo, barangay and bio are all set', function () {
    $barangay = Barangay::factory()->create();
    $user = User::factory()->create(['display_name' => 'Maria', 'photo_path' => 'users/x/a.jpg', 'barangay_id' => $barangay->id]);

    patchMe($user, ['bio' => 'Laundry and house cleaning.'])
        ->assertOk()
        ->assertJsonPath('data.tier', 1)
        ->assertJsonPath('data.profile_complete', true)
        ->assertJsonPath('data.missing', []);

    expect($user->fresh()->tier)->toBe(Tier::ProfileComplete);
});

it('keeps tier 0 while the photo is missing', function () {
    $barangay = Barangay::factory()->create();
    $user = User::factory()->create(['display_name' => 'Maria', 'barangay_id' => $barangay->id]);

    patchMe($user, ['bio' => 'Laundry and house cleaning.'])
        ->assertOk()
        ->assertJsonPath('data.tier', 0)
        ->assertJsonPath('data.missing', ['photo']);
});

it('keeps tier 0 while the bio is missing', function () {
    $barangay = Barangay::factory()->create(['key' => 'lamion']);
    $user = User::factory()->create(['display_name' => 'Maria', 'photo_path' => 'users/x/a.jpg']);

    patchMe($user, ['barangay' => 'lamion'])
        ->assertOk()
        ->assertJsonPath('data.tier', 0)
        ->assertJsonPath('data.missing', ['bio']);
});

it('never lowers a tier 2 user', function () {
    $user = User::factory()->tier2()->create(['photo_path' => 'users/x/a.jpg', 'bio' => 'Old bio']);

    patchMe($user, ['bio' => 'New bio'])->assertOk()->assertJsonPath('data.tier', 2);

    expect($user->fresh()->tier)->toBe(Tier::IdVerified);
});

it('ignores tier, status, phone and legal fields sent by the client', function () {
    $user = User::factory()->create(['phone' => '+639171234567', 'display_name' => 'Maria']);

    patchMe($user, [
        'display_name' => 'Ana',
        'tier' => 2,
        'status' => 'closed',
        'phone' => '+639179999999',
        'legal_name' => 'Someone Else',
        'birth_date' => '1990-01-01',
        'suspended_reason' => 'x',
    ])->assertOk()->assertJsonPath('data.display_name', 'Ana');

    $user->refresh();
    expect($user->tier)->toBe(Tier::PhoneVerified)
        ->and($user->status)->toBe(UserStatus::Active)
        ->and($user->phone)->toBe('+639171234567')
        ->and($user->legal_name)->toBeNull()
        ->and($user->birth_date)->toBeNull()
        ->and($user->suspended_reason)->toBeNull();
});

it('validates the profile fields', function (array $body, string $field) {
    $user = User::factory()->create();

    AuthFixtures::assertValidationError(patchMe($user, $body), $field);
})->with([
    'display_name too short' => [['display_name' => 'A'], 'display_name'],
    'display_name too long' => [['display_name' => str_repeat('a', 41)], 'display_name'],
    'bio too long' => [['bio' => str_repeat('a', 301)], 'bio'],
    'unknown language' => [['language' => 'es'], 'language'],
    'unknown barangay' => [['barangay' => 'atlantis'], 'barangay'],
]);

it('accepts display_name of 2 and 40 characters and a bio of 300', function (array $body) {
    patchMe(User::factory()->create(), $body)->assertOk();
})->with([
    '2 char name' => [['display_name' => 'Al']],
    '40 char name' => [['display_name' => str_repeat('a', 40)]],
    '300 char bio' => [['bio' => str_repeat('a', 300)]],
]);

it('rejects an inactive barangay', function () {
    Barangay::factory()->create(['key' => 'closed-brgy', 'active' => false]);

    AuthFixtures::assertValidationError(patchMe(User::factory()->create(), ['barangay' => 'closed-brgy']), 'barangay');
});

it('refuses to blank a required field once it is set', function (string $field, mixed $blank) {
    $barangay = Barangay::factory()->create();
    $user = User::factory()->create(['display_name' => 'Maria', 'bio' => 'Some bio', 'barangay_id' => $barangay->id]);

    AuthFixtures::assertValidationError(patchMe($user, [$field => $blank]), $field);

    $user->refresh();
    expect([$user->display_name, $user->bio, $user->barangay_id])->toBe(['Maria', 'Some bio', $barangay->id]);
})->with([
    'display_name null' => ['display_name', null],
    'display_name empty' => ['display_name', ''],
    'bio null' => ['bio', null],
    'bio empty' => ['bio', ''],
    'barangay null' => ['barangay', null],
]);

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED', function () {
    $user = User::factory()->create(['status' => UserStatus::Suspended, 'display_name' => 'Maria']);

    assertErrorShape(patchMe($user, ['display_name' => 'Ana']), 403, 'ACCOUNT_SUSPENDED');
    expect($user->fresh()->display_name)->toBe('Maria');
});

it('requires a token', function () {
    assertErrorShape($this->patchJson('/api/v1/me', ['display_name' => 'Ana']), 401, 'UNAUTHENTICATED');
});

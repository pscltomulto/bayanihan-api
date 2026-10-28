<?php

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Enums\VerificationStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('public');
});

it('returns exactly the Me keys', function () {
    $user = User::factory()->create();

    $response = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS);
});

it('returns the owner fields of a fresh tier 0 user', function () {
    $user = User::factory()->create(['phone' => '+639171234567', 'display_name' => 'Maria']);

    $response = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')->assertOk();

    expect($response->json('data'))->toMatchArray([
        'ulid' => $user->ulid,
        'phone' => '+639171234567',
        'display_name' => 'Maria',
        'photo_url' => null,
        'bio' => null,
        'language' => 'fil',
        'barangay' => null,
        'tier' => 0,
        'status' => 'active',
        'suspended_reason' => null,
        'profile_complete' => false,
        'missing' => ['photo', 'barangay', 'bio'],
        'skills' => [],
        'verification' => null,
        'stats' => ['rating_avg' => '0.0', 'rating_count' => 0, 'tasks_done' => 0, 'tasks_posted' => 0, 'standing' => 100],
    ])->and($response->json('data.created_at'))->toMatch(AuthFixtures::ISO_Z);
});

it('lists every missing field, in order, for a user with no profile', function () {
    $user = User::factory()->create(['display_name' => null]);

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.missing', ['display_name', 'photo', 'barangay', 'bio'])
        ->assertJsonPath('data.profile_complete', false);
});

it('returns a complete profile with barangay, photo url, skills and verification', function () {
    $barangay = Barangay::factory()->create(['key' => 'poblacion', 'name' => 'Poblacion']);
    $category = Category::factory()->create(['key' => 'laundry', 'label_en' => 'Laundry', 'label_fil' => 'Paglalaba']);
    $user = User::factory()->tier1()->create([
        'barangay_id' => $barangay->id,
        'bio' => 'Laundry and house cleaning.',
        'photo_path' => 'users/x/abc.jpg',
        'language' => Language::Fil,
    ]);
    $user->skills()->attach($category);
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Pending]);

    $response = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')->assertOk();

    expect($response->json('data'))->toMatchArray([
        'barangay' => ['key' => 'poblacion', 'name' => 'Poblacion'],
        'photo_url' => Storage::disk('public')->url('users/x/abc.jpg'),
        'tier' => 1,
        'profile_complete' => true,
        'missing' => [],
        'skills' => [['key' => 'laundry', 'label' => 'Paglalaba']],
        'verification' => ['status' => 'pending'],
    ]);
});

it('labels skills in the user language', function () {
    $category = Category::factory()->create(['key' => 'laundry', 'label_en' => 'Laundry', 'label_fil' => 'Paglalaba']);
    $user = User::factory()->create(['language' => Language::En]);
    $user->skills()->attach($category);

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.skills', [['key' => 'laundry', 'label' => 'Laundry']]);
});

it('shows the latest verification status', function () {
    $user = User::factory()->tier1()->create();
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Rejected, 'created_at' => now()->subDay()]);
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Pending]);

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.verification', ['status' => 'pending']);
});

it('returns the stats from user_stats with rating_avg as a one decimal string', function () {
    $user = User::factory()->create();
    $user->stats->forceFill(['rating_avg' => 4.8, 'rating_count' => 12, 'tasks_done' => 15, 'tasks_posted' => 3])->save();

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.stats', ['rating_avg' => '4.8', 'rating_count' => 12, 'tasks_done' => 15, 'tasks_posted' => 3, 'standing' => 100]);
});

it('lets a suspended user read their profile and see the reason', function () {
    $user = User::factory()->create(['status' => UserStatus::Suspended, 'suspended_reason' => 'Repeated no-shows']);

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.status', 'suspended')
        ->assertJsonPath('data.suspended_reason', 'Repeated no-shows');
});

it('never exposes legal_name, birth_date or private file paths to the owner either', function () {
    $user = User::factory()->tier2()->create(['legal_name' => 'Maria Clara Santos', 'birth_date' => '1990-04-12']);
    $verification = Verification::factory()->for($user)->create(['status' => VerificationStatus::Approved]);

    $raw = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me')->assertOk()->getContent();

    expect($raw)->not->toContain('Maria Clara Santos')
        ->not->toContain('1990-04-12')
        ->not->toContain($verification->id_image_path)
        ->not->toContain($verification->selfie_path)
        ->and($user->fresh()->tier)->toBe(Tier::IdVerified);
});

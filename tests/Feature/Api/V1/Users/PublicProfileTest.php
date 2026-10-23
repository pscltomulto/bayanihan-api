<?php

use App\Enums\UserStatus;
use App\Enums\VerificationStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\Device;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    // The 404 tests below would pass against a missing route; make them fail until it exists.
    expect(Route::has('api.v1.users.show'))->toBeTrue('Route api.v1.users.show is not defined');
    AuthFixtures::boot();
    Storage::fake('public');
    $this->viewer = User::factory()->create();
});

function viewProfile(string $ulid)
{
    return test()->withToken(AuthFixtures::token(test()->viewer))->getJson("/api/v1/users/{$ulid}");
}

/**
 * A suspended, ID-verified user with every private field filled in.
 */
function fullyLoadedUser(): User
{
    $user = User::factory()->tier2()->create([
        'phone' => '+639178887766',
        'display_name' => 'Maria Santos',
        'bio' => 'Laundry and house cleaning, Lamion area.',
        'photo_path' => 'users/abc/photo.jpg',
        'barangay_id' => Barangay::factory()->create(['key' => 'lamion', 'name' => 'Lamion'])->id,
        'legal_name' => 'Maria Clara Dela Cruz Santos',
        'birth_date' => '1991-03-17',
        'status' => UserStatus::Suspended,
        'suspended_reason' => 'Repeated no-shows in October',
    ]);
    $user->stats->forceFill(['rating_avg' => 4.8, 'rating_count' => 12, 'rating_sum' => 58, 'tasks_done' => 15, 'tasks_posted' => 3, 'dropouts' => 2])->save();
    $user->skills()->attach(Category::factory()->create());
    Device::factory()->for($user)->create(['fcm_token' => 'secret-fcm-token:APA91bXyZ']);
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Approved]);

    return $user;
}

it('returns exactly the allowlisted PublicUser keys', function () {
    $user = fullyLoadedUser();

    $response = viewProfile($user->ulid)->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(AuthFixtures::PUBLIC_USER_KEYS)
        ->and(array_keys($response->json()))->toBe(['data']);
});

it('returns the public values', function () {
    $user = fullyLoadedUser();

    $response = viewProfile($user->ulid)->assertOk();

    expect($response->json('data'))->toMatchArray([
        'ulid' => $user->ulid,
        'display_name' => 'Maria Santos',
        'photo_url' => Storage::disk('public')->url('users/abc/photo.jpg'),
        'bio' => 'Laundry and house cleaning, Lamion area.',
        'barangay' => ['key' => 'lamion', 'name' => 'Lamion'],
        'verified' => true,
        'rating_avg' => '4.8',
        'rating_count' => 12,
        'tasks_done' => 15,
        'tasks_posted' => 3,
    ])->and($response->json('data.member_since'))->toMatch(AuthFixtures::ISO_Z);
});

it('never contains private values anywhere in the response', function () {
    $user = fullyLoadedUser();
    $verification = $user->verifications()->sole();

    $raw = viewProfile($user->ulid)->assertOk()->getContent();

    expect($raw)->not->toContain('+639178887766')
        ->not->toContain('9178887766')
        ->not->toContain('Maria Clara Dela Cruz Santos')
        ->not->toContain('1991-03-17')
        ->not->toContain('Repeated no-shows in October')
        ->not->toContain('secret-fcm-token')
        ->not->toContain($verification->id_image_path)
        ->not->toContain($verification->selfie_path)
        ->not->toContain('"tier"')
        ->not->toContain('"status"')
        ->not->toContain('last_active_at')
        ->not->toContain('"id"');
});

it('shows verified false below tier 2', function () {
    $user = User::factory()->tier1()->create();

    viewProfile($user->ulid)->assertOk()->assertJsonPath('data.verified', false);
});

it('returns null barangay and photo for a bare tier 0 user', function () {
    $user = User::factory()->create();

    viewProfile($user->ulid)
        ->assertOk()
        ->assertJsonPath('data.barangay', null)
        ->assertJsonPath('data.photo_url', null)
        ->assertJsonPath('data.rating_avg', '0.0');
});

it('returns the public profile when users view themselves', function () {
    $raw = viewProfile($this->viewer->ulid)->assertOk();

    expect(array_keys($raw->json('data')))->toEqualCanonicalizing(AuthFixtures::PUBLIC_USER_KEYS)
        ->and($raw->getContent())->not->toContain($this->viewer->phone);
});

it('returns 404 for a closed user', function () {
    $user = User::factory()->create(['status' => UserStatus::Closed]);

    assertErrorShape(viewProfile($user->ulid), 404, 'NOT_FOUND');
});

it('returns 404 for a soft-deleted user', function () {
    $user = User::factory()->create();
    $user->delete();

    assertErrorShape(viewProfile($user->ulid), 404, 'NOT_FOUND');
});

it('returns 404 for the platform user', function () {
    config(['bayanihan.platform_user_phone' => '+639170000001']);
    $platform = User::factory()->create(['phone' => '+639170000001', 'status' => UserStatus::Active]);

    assertErrorShape(viewProfile($platform->ulid), 404, 'NOT_FOUND');
});

it('returns 404 for an unknown ulid', function () {
    assertErrorShape(viewProfile('01JB3X5V8Y2K4M6N8P0Q2R4S6T'), 404, 'NOT_FOUND');
});

it('does not resolve users by numeric id', function () {
    $user = User::factory()->create();

    assertErrorShape(viewProfile((string) $user->id), 404, 'NOT_FOUND');
});

it('requires a token', function () {
    $user = User::factory()->create();

    assertErrorShape($this->getJson("/api/v1/users/{$user->ulid}"), 401, 'UNAUTHENTICATED');
});

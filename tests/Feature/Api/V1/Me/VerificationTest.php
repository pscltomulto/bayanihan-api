<?php

use App\Enums\IdType;
use App\Enums\UserStatus;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('public');
    Storage::fake('private');
});

function submitVerification(User $user, array $overrides = [])
{
    $body = $overrides + [
        'id_type' => 'philsys',
        'id_image' => UploadedFile::fake()->image('id.jpg', 1200, 800),
        'selfie' => UploadedFile::fake()->image('selfie.jpg', 800, 800),
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
    ];

    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/verification', $body, ['Accept' => 'application/json']);
}

const VERIFICATION_KEYS = ['status', 'submitted_at', 'reject_reason', 'reviewed_at'];

it('accepts an ID and selfie from a tier 1 user as pending', function () {
    $this->freezeTime();
    $user = User::factory()->tier1()->create();

    $response = submitVerification($user)->assertCreated();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(VERIFICATION_KEYS)
        ->and($response->json('data'))->toMatchArray(['status' => 'pending', 'reject_reason' => null, 'reviewed_at' => null])
        ->and($response->json('data.submitted_at'))->toMatch(AuthFixtures::ISO_Z);

    $verification = Verification::query()->sole();
    expect($verification->user_id)->toBe($user->id)
        ->and($verification->id_type)->toBe(IdType::Philsys)
        ->and($verification->status)->toBe(VerificationStatus::Pending);
});

it('stores both images on the private disk only', function () {
    $user = User::factory()->tier1()->create();

    submitVerification($user)->assertCreated();

    $verification = Verification::query()->sole();
    expect($verification->id_image_path)->not->toBeNull()
        ->and($verification->selfie_path)->not->toBeNull()
        ->and($verification->id_image_path)->not->toBe($verification->selfie_path);
    Storage::disk('private')->assertExists($verification->id_image_path);
    Storage::disk('private')->assertExists($verification->selfie_path);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('never returns the image paths', function () {
    $user = User::factory()->tier1()->create();

    $raw = submitVerification($user)->assertCreated()->getContent();
    $verification = Verification::query()->sole();

    expect($raw)->not->toContain($verification->id_image_path)
        ->not->toContain($verification->selfie_path)
        ->not->toContain('path');

    $raw = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me/verification')->assertOk()->getContent();
    expect($raw)->not->toContain($verification->id_image_path)
        ->not->toContain($verification->selfie_path)
        ->not->toContain('path');
});

it('accepts every ID type', function (string $type) {
    submitVerification(User::factory()->tier1()->create(), ['id_type' => $type])->assertCreated();
})->with(array_map(fn (IdType $type) => $type->value, IdType::cases()));

it('validates the submission', function (array $overrides, string $field) {
    AuthFixtures::assertValidationError(submitVerification(User::factory()->tier1()->create(), $overrides), $field);
})->with([
    'unknown id type' => fn () => [['id_type' => 'library_card'], 'id_type'],
    'missing id type' => fn () => [['id_type' => null], 'id_type'],
    'id image not an image' => fn () => [['id_image' => UploadedFile::fake()->create('id.pdf', 100, 'application/pdf')], 'id_image'],
    'id image over 8 MB' => fn () => [['id_image' => UploadedFile::fake()->image('id.jpg')->size(8193)], 'id_image'],
    'missing id image' => fn () => [['id_image' => null], 'id_image'],
    'selfie not an image' => fn () => [['selfie' => UploadedFile::fake()->create('selfie.txt', 1, 'text/plain')], 'selfie'],
    'selfie over 8 MB' => fn () => [['selfie' => UploadedFile::fake()->image('selfie.jpg')->size(8193)], 'selfie'],
    'missing selfie' => fn () => [['selfie' => null], 'selfie'],
]);

it('accepts images of exactly 8 MB', function () {
    submitVerification(User::factory()->tier1()->create(), [
        'id_image' => UploadedFile::fake()->image('id.jpg')->size(8192),
        'selfie' => UploadedFile::fake()->image('selfie.jpg')->size(8192),
    ])->assertCreated();
});

it('refuses a tier 0 user with 403 TIER_TOO_LOW', function () {
    $user = User::factory()->create();

    assertErrorShape(submitVerification($user), 403, 'TIER_TOO_LOW');
    expect(Verification::query()->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
});

it('refuses a second submission while one is pending with 409 VERIFICATION_PENDING', function () {
    $user = User::factory()->tier1()->create();
    submitVerification($user)->assertCreated();

    assertErrorShape(submitVerification($user), 409, 'VERIFICATION_PENDING');
    expect(Verification::query()->count())->toBe(1);
});

it('refuses a tier 2 user with 409 ALREADY_VERIFIED', function () {
    $user = User::factory()->tier2()->create();

    assertErrorShape(submitVerification($user), 409, 'ALREADY_VERIFIED');
    expect(Verification::query()->count())->toBe(0);
});

it('refuses a user with an approved verification with 409 ALREADY_VERIFIED', function () {
    $user = User::factory()->tier1()->create();
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Approved, 'reviewed_at' => now()]);

    assertErrorShape(submitVerification($user), 409, 'ALREADY_VERIFIED');
});

it('accepts a new submission after a rejection', function () {
    $user = User::factory()->tier1()->create();
    Verification::factory()->for($user)->create([
        'status' => VerificationStatus::Rejected,
        'reject_reason' => VerificationRejectReason::Blurry,
        'reviewed_at' => now(),
    ]);

    submitVerification($user)->assertCreated()->assertJsonPath('data.status', 'pending');

    expect($user->verifications()->count())->toBe(2);
});

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED', function () {
    $user = User::factory()->tier1()->create(['status' => UserStatus::Suspended]);

    assertErrorShape(submitVerification($user), 403, 'ACCOUNT_SUSPENDED');
    expect(Verification::query()->count())->toBe(0);
});

it('requires a token to submit', function () {
    assertErrorShape($this->postJson('/api/v1/me/verification'), 401, 'UNAUTHENTICATED');
});

// --- GET /me/verification -------------------------------------------------------------

it('returns data null when the user never submitted', function () {
    $user = User::factory()->tier1()->create();

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me/verification')
        ->assertOk()
        ->assertExactJson(['data' => null]);
});

it('returns the latest verification with its review outcome', function () {
    $this->freezeTime();
    $user = User::factory()->tier1()->create();
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Rejected, 'reject_reason' => VerificationRejectReason::Other, 'created_at' => now()->subDays(3), 'reviewed_at' => now()->subDays(2)]);
    Verification::factory()->for($user)->create(['status' => VerificationStatus::Rejected, 'reject_reason' => VerificationRejectReason::Blurry, 'created_at' => now()->subDay(), 'reviewed_at' => now()]);

    $response = $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me/verification')->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(VERIFICATION_KEYS)
        ->and($response->json('data.status'))->toBe('rejected')
        ->and($response->json('data.reject_reason'))->toBe('blurry')
        ->and($response->json('data.submitted_at'))->toBe(now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'))
        ->and($response->json('data.reviewed_at'))->toBe(now()->utc()->format('Y-m-d\TH:i:s\Z'));
});

it('does not show another user verification', function () {
    Verification::factory()->create();
    $user = User::factory()->tier1()->create();

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me/verification')
        ->assertOk()
        ->assertExactJson(['data' => null]);
});

it('lets a suspended user read their verification status', function () {
    $user = User::factory()->tier1()->create(['status' => UserStatus::Suspended]);

    $this->withToken(AuthFixtures::token($user))->getJson('/api/v1/me/verification')->assertOk();
});

it('requires a token to read the status', function () {
    assertErrorShape($this->getJson('/api/v1/me/verification'), 401, 'UNAUTHENTICATED');
});

<?php

use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\Barangay;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('public');
    Storage::fake('private');
});

function uploadPhoto(User $user, UploadedFile $file)
{
    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/photo', ['photo' => $file], ['Accept' => 'application/json']);
}

it('stores the photo on the public disk under users/{ulid}/ with a random name', function () {
    $user = User::factory()->create();

    $response = uploadPhoto($user, UploadedFile::fake()->image('my-face.jpg', 600, 600))->assertOk();

    $path = $user->fresh()->photo_path;
    expect($path)->toStartWith("users/{$user->ulid}/")
        ->and(basename($path))->not->toBe('my-face.jpg')
        ->and(strlen(pathinfo($path, PATHINFO_FILENAME)))->toBeGreaterThanOrEqual(20);
    Storage::disk('public')->assertExists($path);
    Storage::disk('private')->assertDirectoryEmpty('/');
    expect(array_keys($response->json('data')))->toEqualCanonicalizing(AuthFixtures::ME_KEYS)
        ->and($response->json('data.photo_url'))->toBe(Storage::disk('public')->url($path));
});

it('accepts png and jpeg photos', function (string $name) {
    uploadPhoto(User::factory()->create(), UploadedFile::fake()->image($name))->assertOk();
})->with(['photo.png', 'photo.jpeg']);

it('deletes the old photo when it is replaced', function () {
    $user = User::factory()->create();
    uploadPhoto($user, UploadedFile::fake()->image('first.jpg'))->assertOk();
    $old = $user->fresh()->photo_path;

    uploadPhoto($user, UploadedFile::fake()->image('second.jpg'))->assertOk();

    $new = $user->fresh()->photo_path;
    expect($new)->not->toBe($old);
    Storage::disk('public')->assertMissing($old);
    Storage::disk('public')->assertExists($new);
});

it('rejects a file that is not an image', function () {
    AuthFixtures::assertValidationError(
        uploadPhoto(User::factory()->create(), UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf')),
        'photo',
    );
});

it('rejects a gif', function () {
    AuthFixtures::assertValidationError(
        uploadPhoto(User::factory()->create(), UploadedFile::fake()->image('anim.gif')),
        'photo',
    );
});

it('rejects a photo over 5 MB', function () {
    AuthFixtures::assertValidationError(
        uploadPhoto(User::factory()->create(), UploadedFile::fake()->image('big.jpg')->size(5121)),
        'photo',
    );
});

it('accepts a photo of exactly 5 MB', function () {
    uploadPhoto(User::factory()->create(), UploadedFile::fake()->image('max.jpg')->size(5120))->assertOk();
});

it('requires a photo', function () {
    $user = User::factory()->create();

    AuthFixtures::assertValidationError(
        $this->withToken(AuthFixtures::token($user))->postJson('/api/v1/me/photo', []),
        'photo',
    );
});

it('completes tier 1 when the photo is the last missing field', function () {
    $user = User::factory()->create(['display_name' => 'Maria', 'bio' => 'Laundry.', 'barangay_id' => Barangay::factory()->create()->id]);

    uploadPhoto($user, UploadedFile::fake()->image('me.jpg'))
        ->assertOk()
        ->assertJsonPath('data.tier', 1)
        ->assertJsonPath('data.profile_complete', true);

    expect($user->fresh()->tier)->toBe(Tier::ProfileComplete);
});

it('refuses a suspended user with 403 ACCOUNT_SUSPENDED and stores nothing', function () {
    $user = User::factory()->create(['status' => UserStatus::Suspended]);

    assertErrorShape(uploadPhoto($user, UploadedFile::fake()->image('me.jpg')), 403, 'ACCOUNT_SUSPENDED');

    expect($user->fresh()->photo_path)->toBeNull();
    Storage::disk('public')->assertDirectoryEmpty('/');
});

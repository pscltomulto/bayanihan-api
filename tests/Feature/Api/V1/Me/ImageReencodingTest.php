<?php

use App\Models\User;
use App\Models\Verification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;

beforeEach(function () {
    AuthFixtures::boot();
    Storage::fake('public');
    Storage::fake('private');
});

function postPhoto(User $user, $file)
{
    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/photo', ['photo' => $file], ['Accept' => 'application/json']);
}

function postVerification(User $user, array $files)
{
    return test()->withToken(AuthFixtures::token($user))->post('/api/v1/me/verification', $files + [
        'id_type' => 'philsys',
        'id_image' => ImageFixtures::fakeJpeg(800, 500, 'id.jpg'),
        'selfie' => ImageFixtures::fakeJpeg(600, 600, 'selfie.jpg'),
    ], ['Accept' => 'application/json']);
}

it('builds a fixture that really carries GPS EXIF', function () {
    $fixture = ImageFixtures::jpegWithGps();
    $exif = exif_read_data($fixture->getRealPath());

    expect($exif)->toHaveKey('GPSLatitude')
        ->and($exif['GPSLatitudeRef'])->toBe('N');
});

it('stores the profile photo as a JPEG with no GPS or other EXIF', function () {
    $user = User::factory()->create();

    postPhoto($user, ImageFixtures::jpegWithGps())->assertOk();

    $path = $user->fresh()->photo_path;
    $stored = Storage::disk('public')->path($path);
    $exif = @exif_read_data($stored);
    expect($path)->toEndWith('.jpg')
        ->and(getimagesize($stored)[2])->toBe(IMAGETYPE_JPEG)
        ->and(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude')
        ->and(is_array($exif) ? array_keys($exif['SECTIONS_FOUND'] ?? []) : [])->not->toContain('EXIF');
});

it('re-encodes a png photo as .jpg', function () {
    $user = User::factory()->create();

    postPhoto($user, ImageFixtures::fakeJpeg(300, 200, 'me.png'))->assertOk();

    $path = $user->fresh()->photo_path;
    expect($path)->toEndWith('.jpg')
        ->and(getimagesize(Storage::disk('public')->path($path))[2])->toBe(IMAGETYPE_JPEG);
});

it('scales the profile photo so its longest side is 1024', function (int $width, int $height, array $expected) {
    $user = User::factory()->create();

    postPhoto($user, ImageFixtures::fakeJpeg($width, $height))->assertOk();

    $size = getimagesize(Storage::disk('public')->path($user->fresh()->photo_path));
    expect([$size[0], $size[1]])->toBe($expected);
})->with([
    'wide' => [2000, 1000, [1024, 512]],
    'tall' => [600, 1200, [512, 1024]],
    'small stays' => [400, 300, [400, 300]],
]);

it('rejects a photo over 40 megapixels before decoding it', function () {
    $user = User::factory()->create();

    AuthFixtures::assertValidationError(postPhoto($user, ImageFixtures::pngHeaderOnly(8000, 5001)), 'photo');

    expect($user->fresh()->photo_path)->toBeNull();
    Storage::disk('public')->assertDirectoryEmpty('/');
});

it('rejects a photo that can not be decoded', function () {
    $user = User::factory()->create();

    AuthFixtures::assertValidationError(postPhoto($user, ImageFixtures::pngHeaderOnly(100, 100, 'broken.png')), 'photo');

    expect($user->fresh()->photo_path)->toBeNull();
});

it('stores the ID image and selfie as JPEGs with no GPS, longest side at most 2048', function () {
    $user = User::factory()->tier1()->create();

    postVerification($user, [
        'id_image' => ImageFixtures::jpegWithGps(),
        'selfie' => ImageFixtures::fakeJpeg(3000, 1500, 'selfie.png'),
    ])->assertCreated();

    $verification = Verification::query()->sole();
    $id = Storage::disk('private')->path($verification->id_image_path);
    $selfie = Storage::disk('private')->path($verification->selfie_path);
    $exif = @exif_read_data($id);

    expect($verification->id_image_path)->toEndWith('.jpg')
        ->and($verification->selfie_path)->toEndWith('.jpg')
        ->and(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude')
        ->and(array_slice(getimagesize($selfie), 0, 3))->toBe([2048, 1024, IMAGETYPE_JPEG]);
});

it('rejects an oversized ID image and stores nothing', function (string $field) {
    $user = User::factory()->tier1()->create();

    AuthFixtures::assertValidationError(postVerification($user, [$field => ImageFixtures::pngHeaderOnly(10000, 4001)]), $field);

    expect(Verification::query()->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
})->with(['id_image', 'selfie']);

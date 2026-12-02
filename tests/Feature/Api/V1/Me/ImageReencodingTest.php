<?php

use App\Models\User;
use App\Models\Verification;
use App\Support\JpegImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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
        'id_consent_version' => (string) config('bayanihan.legal.id_consent_version'),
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

it('rejects a photo over its format pixel cap before decoding it', function (string $format) {
    $user = User::factory()->create();
    $file = $format === 'png' ? ImageFixtures::pngHeaderOnly(4000, 2001) : ImageFixtures::jpegHeaderOnly(5000, 3201);

    $response = postPhoto($user, $file);

    AuthFixtures::assertValidationError($response, 'photo');
    expect($response->json('errors.photo.0'))->toContain('megapixels')
        ->and($user->fresh()->photo_path)->toBeNull();
    Storage::disk('public')->assertDirectoryEmpty('/');
})->with(['PNG over 8 MP' => 'png', 'JPEG over 16 MP' => 'jpeg']);

it('refuses an image type other than JPEG, PNG or WebP', function () {
    $gif = UploadedFile::fake()->image('anim.gif', 10, 10);

    expect(fn () => JpegImage::reencode($gif, 'photo', 1024))->toThrow(ValidationException::class);
});

it('turns the photo upright for every EXIF orientation', function (int $orientation, array $size, array $red, array $white) {
    $user = User::factory()->create();
    $bytes = ImageFixtures::withExif(ImageFixtures::jpegBytes(ImageFixtures::markedImage()), $orientation);

    postPhoto($user, UploadedFile::fake()->createWithContent('turned.jpg', $bytes))->assertOk();

    $stored = imagecreatefromjpeg(Storage::disk('public')->path($user->fresh()->photo_path));
    $color = function (array $point) use ($stored): array {
        $rgb = imagecolorat($stored, $point[0], $point[1]);

        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    };

    [$r, $g, $b] = $color($red);
    [$wr, $wg, $wb] = $color($white);
    expect([imagesx($stored), imagesy($stored)])->toBe($size)
        ->and($r)->toBeGreaterThan(200)->and($g)->toBeLessThan(60)->and($b)->toBeLessThan(60)
        ->and(min($wr, $wg, $wb))->toBeGreaterThan(200);
})->with([
    '1 as stored' => [1, [80, 40], [70, 10], [10, 30]],
    '2 mirrored' => [2, [80, 40], [10, 10], [70, 30]],
    '3 rotated 180' => [3, [80, 40], [10, 30], [70, 10]],
    '4 flipped' => [4, [80, 40], [70, 30], [10, 10]],
    '5 transposed' => [5, [40, 80], [10, 70], [30, 10]],
    '6 rotated clockwise' => [6, [40, 80], [30, 70], [10, 10]],
    '7 transversed' => [7, [40, 80], [30, 10], [10, 70]],
    '8 rotated counter-clockwise' => [8, [40, 80], [10, 10], [30, 70]],
]);

it('allows 10 photo uploads per user per hour and refuses the 11th', function () {
    $user = User::factory()->create();

    foreach (range(1, 10) as $i) {
        app('auth')->forgetGuards();
        postPhoto($user, ImageFixtures::fakeJpeg(50, 50))->assertOk();
    }

    app('auth')->forgetGuards();
    AuthFixtures::assertThrottled(postPhoto($user, ImageFixtures::fakeJpeg(50, 50)));

    app('auth')->forgetGuards();
    postPhoto(User::factory()->create(), ImageFixtures::fakeJpeg(50, 50))->assertOk();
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

    $response = postVerification($user, [$field => ImageFixtures::pngHeaderOnly(4000, 2001)]);

    AuthFixtures::assertValidationError($response, $field);
    expect($response->json("errors.{$field}.0"))->toContain('megapixels');

    expect(Verification::query()->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
})->with(['id_image', 'selfie']);

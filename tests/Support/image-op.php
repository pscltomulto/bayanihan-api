<?php

/*
|--------------------------------------------------------------------------
| Test-only image helper (used by tests/Feature/Api/V1/Me/ImageMemoryTest)
|--------------------------------------------------------------------------
|
| Runs in its own PHP process so a test can measure peak memory under a real
| memory_limit (-d memory_limit=128M); a fatal error there fails the test.
|
|   php tests/Support/image-op.php make {jpeg|png|webp} {width} {height} {orientation|0} {out}
|   php tests/Support/image-op.php reencode {path} {maxSide}
|   php tests/Support/image-op.php refuse {path} {maxSide}
|
| reencode boots the app first, so the peak includes the framework, and prints {"ok":true,"width":..,"height":..,"peak":bytes,"limit":"128M"}.
| refuse does the same but expects a validation error and prints {"ok":false,"error":"..","peak":bytes,"limit":"128M"};
| an image it can decode prints {"ok":true,...}, and one that exhausts memory dies with a fatal error.
*/

use App\Support\JpegImage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\Support\ImageFixtures;

require __DIR__.'/../../vendor/autoload.php';

$op = $argv[1] ?? '';

if ($op === 'make') {
    [, , $type, $width, $height, $orientation, $out] = $argv;
    $image = imagecreatetruecolor((int) $width, (int) $height);
    imagefilledrectangle($image, 0, 0, (int) $width - 1, (int) $height - 1, (int) imagecolorallocate($image, 30, 120, 200));

    match ($type) {
        'jpeg' => file_put_contents($out, (int) $orientation > 0
            ? ImageFixtures::withExif(ImageFixtures::jpegBytes($image), (int) $orientation)
            : ImageFixtures::jpegBytes($image)),
        'png' => imagepng($image, $out),
        'webp' => imagewebp($image, $out),
    };

    exit(0);
}

if ($op === 'reencode') {
    [, , $path, $maxSide] = $argv;

    // Boot the framework first so the peak includes its baseline, as in a request.
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $jpeg = JpegImage::reencode(new UploadedFile($path, basename($path), null, null, true), 'photo', (int) $maxSide);
    $size = getimagesizefromstring($jpeg);

    echo json_encode([
        'ok' => true,
        'width' => $size[0],
        'height' => $size[1],
        'peak' => memory_get_peak_usage(true),
        'limit' => ini_get('memory_limit'),
    ]), PHP_EOL;

    exit(0);
}

if ($op === 'refuse') {
    [, , $path, $maxSide] = $argv;

    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    try {
        $jpeg = JpegImage::reencode(new UploadedFile($path, basename($path), null, null, true), 'photo', (int) $maxSide);
        $result = ['ok' => true, 'bytes' => strlen($jpeg)];
    } catch (ValidationException $e) {
        $result = ['ok' => false, 'error' => $e->getMessage()];
    }

    echo json_encode($result + ['peak' => memory_get_peak_usage(true), 'limit' => ini_get('memory_limit')]), PHP_EOL;

    exit(0);
}

fwrite(STDERR, "Unknown op [{$op}].\n");
exit(2);

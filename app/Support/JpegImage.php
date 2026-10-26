<?php

namespace App\Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes an uploaded image as a fresh JPEG: decoded with GD, turned
 * upright, scaled down and written without any metadata (EXIF GPS included).
 */
final class JpegImage
{
    public const MAX_PIXELS = 40_000_000;

    public const QUALITY = 85;

    /**
     * @return string the JPEG bytes
     *
     * @throws ValidationException on $field when the file is too large or can't be decoded
     */
    public static function reencode(UploadedFile $file, string $field, int $maxSide): string
    {
        $path = (string) $file->getRealPath();
        $label = str_replace('_', ' ', $field);

        // Read from the header only, before anything is decoded.
        $size = @getimagesize($path);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw ValidationException::withMessages([$field => "The {$label} could not be read as an image."]);
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages([$field => "The {$label} is too large: at most 40 megapixels."]);
        }

        self::reserveMemory($size[0] * $size[1]);
        $source = @imagecreatefromstring((string) file_get_contents($path));

        if ($source === false) {
            throw ValidationException::withMessages([$field => "The {$label} could not be read as an image."]);
        }

        if ($size[2] === IMAGETYPE_JPEG) {
            $source = self::upright($source, $path);
        }

        [$width, $height] = [imagesx($source), imagesy($source)];
        $scale = min(1, $maxSide / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($target, null, self::QUALITY);

        return (string) ob_get_clean();
    }

    /**
     * GD keeps about 5 bytes per pixel in memory; a 40 MP image needs ~200 MB,
     * more than the default 128M memory_limit.
     */
    private static function reserveMemory(int $pixels): void
    {
        $limit = (string) ini_get('memory_limit');
        $needed = memory_get_usage() + $pixels * 5 + 64 * 1024 * 1024;

        if ($limit !== '-1' && ini_parse_quantity($limit) < $needed) {
            ini_set('memory_limit', (string) $needed);
        }
    }

    /**
     * Applies the EXIF orientation, since the re-encoded file has no EXIF to carry it.
     */
    private static function upright(GdImage $image, string $path): GdImage
    {
        $exif = @exif_read_data($path);
        $angle = match (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}

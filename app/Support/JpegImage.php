<?php

namespace App\Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Re-encodes an uploaded image as a fresh JPEG: decoded with GD, scaled down,
 * turned upright and written without any metadata (EXIF GPS included).
 *
 * Everything fits the default 128M memory_limit: GD holds a decoded JPEG at
 * about 4 bytes per pixel and a PNG or WebP at about 8, so the pixel caps are
 * per format, and the source is freed before the small copy is rotated.
 */
final class JpegImage
{
    /**
     * @var array<int, int> pixel cap per IMAGETYPE_* constant
     */
    public const MAX_PIXELS = [
        IMAGETYPE_JPEG => 16_000_000,
        IMAGETYPE_PNG => 8_000_000,
        IMAGETYPE_WEBP => 8_000_000,
    ];

    public const QUALITY = 85;

    /**
     * @return string the JPEG bytes
     *
     * @throws ValidationException on $field for an unsupported, oversized or undecodable image
     */
    public static function reencode(UploadedFile $file, string $field, int $maxSide): string
    {
        $path = (string) $file->getRealPath();
        $label = str_replace('_', ' ', $field);
        $unreadable = "The {$label} could not be read as an image.";

        // Header only: nothing is decoded until the type and size are known.
        $size = @getimagesize($path);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw ValidationException::withMessages([$field => $unreadable]);
        }

        [$width, $height, $type] = $size;
        $cap = self::MAX_PIXELS[$type] ?? null;

        if ($cap === null) {
            throw ValidationException::withMessages([$field => "The {$label} must be a JPEG, PNG or WebP image."]);
        }

        if ($width * $height > $cap) {
            $megapixels = intdiv($cap, 1_000_000);

            throw ValidationException::withMessages([$field => "The {$label} is too large: at most {$megapixels} megapixels."]);
        }

        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            default => @imagecreatefromwebp($path),
        };

        if ($source === false) {
            throw ValidationException::withMessages([$field => $unreadable]);
        }

        $scale = min(1, $maxSide / max($width, $height));
        $target = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        // Not imagefill: its flood fill allocates a stack the size of the image.
        imagefilledrectangle($target, 0, 0, imagesx($target) - 1, imagesy($target) - 1, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);
        unset($source);

        if ($type === IMAGETYPE_JPEG) {
            $target = self::upright($target, self::orientation($path));
        }

        ob_start();
        imagejpeg($target, null, self::QUALITY);

        return (string) ob_get_clean();
    }

    private static function orientation(string $path): int
    {
        $exif = @exif_read_data($path);

        return is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
    }

    /**
     * Applies the EXIF orientation, since the re-encoded file has no EXIF to
     * carry it. imagerotate turns counter-clockwise.
     */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}

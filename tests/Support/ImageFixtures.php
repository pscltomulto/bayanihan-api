<?php

namespace Tests\Support;

use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Hand-built image files: GD can't write EXIF, and header-only files let a
 * test claim huge dimensions without allocating them.
 */
final class ImageFixtures
{
    /**
     * A JPEG with an EXIF APP1 segment holding GPSLatitudeRef N and GPSLatitude 5° 2' 30".
     */
    public static function jpegWithGps(int $width = 64, int $height = 48): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('gps.jpg', self::withExif(self::jpegBytes(imagecreatetruecolor($width, $height)), gps: true));
    }

    /**
     * JPEG bytes of the image with an EXIF segment: an Orientation tag and/or GPS tags.
     */
    public static function withExif(string $jpeg, ?int $orientation = null, bool $gps = false): string
    {
        // Little-endian TIFF. IFD0 starts at 8 with up to two entries; the GPS IFD
        // and its rationals follow it.
        $entries = [];

        if ($orientation !== null) {
            $entries[] = pack('vvV', 0x0112, 3, 1).pack('vv', $orientation, 0);
        }

        $ifd0Size = 2 + 12 * (count($entries) + ($gps ? 1 : 0)) + 4;
        $gpsOffset = 8 + $ifd0Size;

        if ($gps) {
            $entries[] = pack('vvVV', 0x8825, 4, 1, $gpsOffset);
        }

        $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', count($entries)).implode('', $entries).pack('V', 0);

        if ($gps) {
            $rationals = $gpsOffset + 2 + 24 + 4;
            $tiff .= pack('v', 2)
                .pack('vvV', 0x0001, 2, 2)."N\0\0\0"
                .pack('vvVV', 0x0002, 5, 3, $rationals)
                .pack('V', 0)
                .pack('VVVVVV', 5, 1, 2, 1, 30, 1);
        }

        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\0\0".$tiff;

        return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
    }

    public static function jpegBytes(GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * An 80x40 white image with a red 20x20 block in its top-right corner.
     */
    public static function markedImage(): GdImage
    {
        $image = imagecreatetruecolor(80, 40);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 60, 0, 79, 19, (int) imagecolorallocate($image, 255, 0, 0));

        return $image;
    }

    /**
     * A PNG whose header claims the dimensions but which has no image data.
     */
    public static function pngHeaderOnly(int $width, int $height, string $name = 'huge.png'): UploadedFile
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent($name, $png);
    }

    /**
     * A JPEG with only a SOF0 header claiming the dimensions.
     */
    public static function jpegHeaderOnly(int $width, int $height): UploadedFile
    {
        $sof = "\xFF\xC0".pack('n', 17).pack('C', 8).pack('nn', $height, $width).pack('C', 3)
            ."\x01\x22\x00\x02\x11\x01\x03\x11\x01";

        return UploadedFile::fake()->createWithContent('huge.jpg', "\xFF\xD8".$sof."\xFF\xD9");
    }

    public static function fakeJpeg(int $width, int $height, string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }
}

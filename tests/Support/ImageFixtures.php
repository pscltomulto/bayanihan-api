<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Hand-built image files: GD can't write EXIF, and a header-only PNG lets a
 * test claim huge dimensions without allocating them.
 */
final class ImageFixtures
{
    /**
     * A JPEG with an EXIF APP1 segment holding GPSLatitudeRef N and GPSLatitude 5° 2' 30".
     */
    public static function jpegWithGps(int $width = 64, int $height = 48): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        // Little-endian TIFF: IFD0 at 8 points at the GPS IFD at 26, whose rationals start at 56.
        $tiff = 'II'.pack('v', 42).pack('V', 8)
            .pack('v', 1).pack('vvVV', 0x8825, 4, 1, 26).pack('V', 0)
            .pack('v', 2)
            .pack('vvV', 0x0001, 2, 2)."N\0\0\0"
            .pack('vvVV', 0x0002, 5, 3, 56)
            .pack('V', 0)
            .pack('VVVVVV', 5, 1, 2, 1, 30, 1);

        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\0\0".$tiff;

        return UploadedFile::fake()->createWithContent('gps.jpg', substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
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

    public static function fakeJpeg(int $width, int $height, string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }
}

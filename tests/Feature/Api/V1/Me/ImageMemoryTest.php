<?php

use Symfony\Component\Process\Process;

/*
| Each image is re-encoded in a child process under the default 128M
| memory_limit, with the framework booted, so a decode or rotate that needs
| more is a fatal error there. The peak must also leave 16 MB of headroom.
*/

const IMAGE_PEAK_BUDGET = 112 * 1024 * 1024;

function imageOp(array $args, string $memoryLimit): Process
{
    $process = new Process([PHP_BINARY, '-d', "memory_limit={$memoryLimit}", base_path('tests/Support/image-op.php'), ...$args], base_path(), null, null, 120);
    $process->run();

    return $process;
}

it('re-encodes the largest allowed image of each format within 128M', function (string $type, int $width, int $height, int $orientation, int $maxSide, array $expected) {
    $path = tempnam(sys_get_temp_dir(), 'img');

    try {
        $make = imageOp(['make', $type, (string) $width, (string) $height, (string) $orientation, $path], '1G');
        expect($make->getExitCode())->toBe(0, $make->getErrorOutput());

        $process = imageOp(['reencode', $path, (string) $maxSide], '128M');
        expect($process->getExitCode())->toBe(0, 'reencode failed: '.$process->getOutput().$process->getErrorOutput());

        $result = json_decode(trim($process->getOutput()), true);

        expect($result['limit'])->toBe('128M')
            ->and([$result['width'], $result['height']])->toBe($expected)
            ->and($result['peak'])->toBeLessThan(IMAGE_PEAK_BUDGET);
    } finally {
        @unlink($path);
    }
})->with([
    '16 MP JPEG, orientation 6, ID size' => ['jpeg', 5000, 3200, 6, 2048, [1311, 2048]],
    '16 MP JPEG, orientation 5, photo size' => ['jpeg', 5000, 3200, 5, 1024, [655, 1024]],
    '16 MP square JPEG, orientation 8, ID size' => ['jpeg', 4000, 4000, 8, 2048, [2048, 2048]],
    '8 MP PNG' => ['png', 4000, 2000, 0, 2048, [2048, 1024]],
    '8 MP WebP' => ['webp', 4000, 2000, 0, 2048, [2048, 1024]],
]);

it('refuses an image far over its pixel cap at 128M without decoding it (:dataset)', function (string $type, int $width, int $height) {
    // Decoding these would need about 190 MB, so without the pixel cap the child dies at 128M.
    $path = tempnam(sys_get_temp_dir(), 'img');

    try {
        $make = imageOp(['make', $type, (string) $width, (string) $height, '0', $path], '1G');
        expect($make->getExitCode())->toBe(0, $make->getErrorOutput());

        $process = imageOp(['refuse', $path, '2048'], '128M');
        expect($process->getExitCode())->toBe(0, 'refuse crashed: '.$process->getOutput().$process->getErrorOutput());

        $result = json_decode(trim($process->getOutput()), true);

        expect($result['limit'])->toBe('128M')
            ->and($result['ok'])->toBeFalse()
            ->and($result['error'])->toContain('megapixels')
            ->and($result['peak'])->toBeLessThan(IMAGE_PEAK_BUDGET);
    } finally {
        @unlink($path);
    }
})->with([
    '48 MP JPEG' => ['jpeg', 8000, 6000],
    '24 MP PNG' => ['png', 6000, 4000],
    '24 MP WebP' => ['webp', 6000, 4000],
]);

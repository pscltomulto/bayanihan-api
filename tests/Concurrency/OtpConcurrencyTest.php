<?php

use App\Models\OtpCode;
use Database\Seeders\SettingSeeder;
use Symfony\Component\Process\Process;

/*
| Parallel PHP processes request a code for one phone at the same instant. The
| rate-limit counters live in the shared database cache store, so only an
| atomic increment-then-compare lets exactly one through the 60 second cooldown.
*/

const OTP_RACERS = 12;

beforeEach(fn () => (new SettingSeeder)->run());

/**
 * @return array<string, string>
 */
function otpChildEnv(): array
{
    $connection = config('database.connections.'.config('database.default'));

    return [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => (string) config('database.default'),
        'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'),
        'DB_PORT' => (string) ($connection['port'] ?? '3306'),
        'DB_DATABASE' => (string) $connection['database'],
        'DB_USERNAME' => (string) ($connection['username'] ?? ''),
        'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
        'DB_URL' => '',
        'CACHE_STORE' => 'database',
        'OTP_DRIVER' => 'fake',
        'QUEUE_CONNECTION' => 'sync',
        'BROADCAST_CONNECTION' => 'null',
        'SESSION_DRIVER' => 'array',
    ];
}

it('sends at most one code within the cooldown when many requests race for one phone', function () {
    $startAt = sprintf('%.6F', microtime(true) + 3);

    $processes = array_map(function (int $i) use ($startAt) {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/otp-op.php'), '+639171234567', "race-device-{$i}", "198.51.100.{$i}", $startAt],
            base_path(), otpChildEnv(), null, 60,
        );
        $process->start();

        return $process;
    }, range(1, OTP_RACERS));

    $results = array_map(function (Process $process) {
        $process->wait();
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));

        expect($process->getExitCode())->toBe(0, 'otp-op failed: '.$process->getOutput().$process->getErrorOutput());

        return json_decode((string) end($lines), true);
    }, $processes);

    $outcomes = collect($results)->map(fn (array $r) => $r['ok'] ? 'sent' : $r['status'])->countBy()->all();

    expect($outcomes)->toEqual(['sent' => 1, 429 => OTP_RACERS - 1])
        ->and(OtpCode::query()->where('phone', '+639171234567')->count())->toBe(1);
})->repeat(3);

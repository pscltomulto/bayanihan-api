<?php

namespace Tests\Support;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Starts several tests/Support/task-op.php processes, waits until all have
 * booted (READY), releases them together (GO) and collects their JSON results.
 */
final class TaskRace
{
    /** How long each child keeps its first row lock, so the others must wait. */
    public const HOLD_MS = 250;

    /**
     * @return array<string, string>
     */
    public static function env(): array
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
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null',
            'PUSH_DRIVER' => 'log',
            'SESSION_DRIVER' => 'array',
            'TASK_OP_HOLD_MS' => (string) self::HOLD_MS,
        ];
    }

    /**
     * @param  list<list<string>>  $ops  argument lists for task-op.php, one per racer
     * @param  array<int, array<string, string>>  $envs  extra environment per racer, by index (e.g. TASK_OP_NOW)
     * @return list<array<string, mixed>>
     */
    public static function race(array $ops, array $envs = []): array
    {
        $racers = array_map(function (array $args, int $i) use ($envs) {
            $input = new InputStream;
            $process = new Process([PHP_BINARY, base_path('tests/Support/task-op.php'), ...$args], base_path(), ($envs[$i] ?? []) + self::env(), null, 120);
            $process->setInput($input);
            $process->start();

            return [$process, $input];
        }, $ops, array_keys($ops));

        foreach ($racers as [$process]) {
            $process->waitUntil(fn (string $type, string $output) => str_contains($process->getOutput(), 'READY'));
        }

        foreach ($racers as [, $input]) {
            $input->write("GO\n");
            $input->close();
        }

        // Symfony writes queued input only while it polls, and wait() polls just one process.
        while (in_array(true, array_map(fn (array $racer) => $racer[0]->isRunning(), $racers), true)) {
            usleep(1000);
        }

        return array_map(function (array $racer) {
            $racer[0]->wait();
            $lines = array_values(array_filter(explode("\n", trim($racer[0]->getOutput()))));
            $result = json_decode((string) end($lines), true);

            expect($racer[0]->getExitCode())->toBe(0, 'task-op failed: '.$racer[0]->getOutput().$racer[0]->getErrorOutput())
                ->and($result)->toBeArray();

            return $result;
        }, $racers);
    }

    /**
     * Every process sent its first locking query before the first one to get
     * its lock let go, so all of them really raced for the same rows.
     *
     * @param  list<array<string, mixed>>  $results
     */
    public static function overlapped(array $results): bool
    {
        $lockedAt = array_column($results, 'locked_at');
        $startedAt = array_column($results, 'first_lock_started_at');

        if (in_array(null, $lockedAt, true) || in_array(null, $startedAt, true)) {
            return false;
        }

        return max($startedAt) < min($lockedAt) + self::HOLD_MS / 1000;
    }

    /**
     * Prepare, race and require overlap; when the processes did not overlap,
     * reset the tables and try once more, then fail. A race that never
     * overlapped proves nothing.
     *
     * @param  \Closure(): array{0: mixed, 1: list<list<string>>, 2?: array<int, array<string, string>>}  $prepare  returns [context, ops] or [context, ops, envs]
     * @param  \Closure(): void  $reset
     * @return array{0: mixed, 1: list<array<string, mixed>>}
     */
    public static function overlapping(\Closure $prepare, \Closure $reset): array
    {
        foreach ([1, 2] as $attempt) {
            [$context, $ops, $envs] = array_pad($prepare(), 3, []);
            $results = self::race($ops, $envs);

            if (self::overlapped($results)) {
                return [$context, $results];
            }

            $reset();
            TaskFixtures::boot();
        }

        test()->fail('The task-op processes did not overlap in two attempts: '.json_encode($results));
    }
}

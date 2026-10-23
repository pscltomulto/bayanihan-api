<?php

use App\Models\LedgerEntry;
use App\Models\Task;
use App\Services\LedgerAuditor;
use Symfony\Component\Process\Process;
use Tests\Support\WalletFixtures as W;

/*
| Two separate PHP processes, each with its own DB connection, race on the
| same wallet. The child processes must see committed rows, so this suite
| uses DatabaseTruncation (tests/Pest.php, ->in('Concurrency')) instead of the
| RefreshDatabase transaction used by tests/Feature. The children run
| tests/Support/wallet-op.php, which boots the app against the same testing DB.
*/

beforeEach(fn () => W::boot());

/**
 * Start two wallet-op processes that fire at the same instant; return their JSON results.
 *
 * @param  array{0: string, 1: int, 2: string}  $a
 * @param  array{0: string, 1: int, 2: string}  $b
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function race(array $a, array $b): array
{
    $connection = config('database.connections.'.config('database.default'));
    $env = [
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
        'SESSION_DRIVER' => 'array',
    ];
    $startAt = sprintf('%.6F', microtime(true) + 3);

    $processes = array_map(function (array $args) use ($env, $startAt) {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/wallet-op.php'), $args[0], (string) $args[1], $args[2], $startAt],
            base_path(),
            $env,
            null,
            60,
        );
        $process->start();

        return $process;
    }, [$a, $b]);

    return array_map(function (Process $process) {
        $process->wait();
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
        $result = json_decode((string) end($lines), true);

        expect($process->getExitCode())->toBe(0, 'wallet-op failed: '.$process->getOutput().$process->getErrorOutput())
            ->and($result)->toBeArray();

        return $result;
    }, $processes);
}

it('never overspends when two processes lock two tasks against one balance', function () {
    $poster = W::user();
    W::fund($poster, 300);
    $first = W::task($poster, 200);
    $second = W::task($poster, 200);

    $results = race(['lock', $first->id, "lock:task:{$first->id}"], ['lock', $second->id, "lock:task:{$second->id}"]);

    $codes = collect($results)->map(fn ($r) => $r['ok'] ? 'OK' : $r['code'])->sort()->values()->all();
    $wallet = W::wallet($poster);

    expect($codes)->toBe(['INSUFFICIENT_POINTS', 'OK'])
        ->and($wallet->available)->toBe(100)
        ->and($wallet->locked)->toBe(200)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->distinct()->count('group_ulid'))->toBe(1)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->count())->toBe(2)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(3);

it('pays out once when two processes release the same task with the same key', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();

    $results = race(['release', $task->id, "release:task:{$task->id}"], ['release', $task->id, "release:task:{$task->id}"]);

    $replayed = collect($results)->map(fn ($r) => $r['ok'] ? ($r['replayed'] ? 'replayed' : 'fresh') : $r['code'])->sort()->values()->all();

    expect($replayed)->toBe(['fresh', 'replayed'])
        ->and($results[0]['group'])->toBe($results[1]['group'])
        ->and(LedgerEntry::query()->where('type', 'task_payout')->count())->toBe(1)
        ->and(W::wallet($task->worker_id)->available)->toBe(190)
        ->and(W::wallet($platform)->available)->toBe(10)
        ->and(W::wallet($task->poster_id)->locked)->toBe(0)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(3);

it('starts each concurrency test from truncated tables on the testing database', function () {
    expect((string) config('database.connections.'.config('database.default').'.database'))->toEndWith('_testing')
        ->and(Task::query()->count())->toBe(0);
});

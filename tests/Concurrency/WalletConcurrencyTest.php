<?php

use App\Models\LedgerEntry;
use App\Models\Task;
use App\Services\LedgerAuditor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\WalletFixtures as W;

/*
| Two separate PHP processes, each with its own DB connection, race on the
| same wallet. The child processes must see committed rows, so this suite
| uses DatabaseTruncation (tests/Pest.php, ->in('Concurrency')) instead of the
| RefreshDatabase transaction used by tests/Feature. The children run
| tests/Support/wallet-op.php, which boots the app against the same testing DB.
*/

/**
 * How long each child keeps its wallet locks, so the other one must wait.
 */
const HOLD_MS = 400;

beforeEach(fn () => W::boot());

/**
 * Environment for a wallet-op.php child on the testing database.
 *
 * @return array<string, string>
 */
function childEnv(): array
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
        'SESSION_DRIVER' => 'array',
        'WALLET_OP_HOLD_MS' => (string) HOLD_MS,
    ];
}

/**
 * @param  list<string>  $args
 */
function walletOp(array $args): Process
{
    return new Process([PHP_BINARY, base_path('tests/Support/wallet-op.php'), ...$args], base_path(), childEnv(), null, 60);
}

/**
 * @return array<string, mixed>
 */
function walletOpResult(Process $process): array
{
    $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
    $result = json_decode((string) end($lines), true);

    expect($process->getExitCode())->toBe(0, 'wallet-op failed: '.$process->getOutput().$process->getErrorOutput())
        ->and($result)->toBeArray();

    return $result;
}

/**
 * Start two wallet-op processes, wait until both have booted (READY), then
 * release them together (GO); return their JSON results.
 *
 * @param  array{0: string, 1: int}  $a
 * @param  array{0: string, 1: int}  $b
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function race(array $a, array $b): array
{
    $racers = array_map(function (array $args) {
        $input = new InputStream;
        $process = walletOp([$args[0], (string) $args[1]]);
        $process->setInput($input);
        $process->start();

        return [$process, $input];
    }, [$a, $b]);

    foreach ($racers as [$process]) {
        $process->waitUntil(fn (string $type, string $output) => str_contains($process->getOutput(), 'READY'));
    }

    foreach ($racers as [, $input]) {
        $input->write("GO\n");
        $input->close();
    }

    // Symfony writes queued input only while it polls a process, and wait() polls
    // just the one it waits for: poll all of them so every racer gets GO now.
    while (in_array(true, array_map(fn (array $racer) => $racer[0]->isRunning(), $racers), true)) {
        usleep(1000);
    }

    return array_map(function (array $racer) {
        $racer[0]->wait();

        return walletOpResult($racer[0]);
    }, $racers);
}

/**
 * The second process sent its first locking query while the first still held
 * the wallet locks, so the two really raced. The wallets query itself can't be
 * the measure: by the lock order the second blocks on the record row first
 * and only sends it once the first has committed.
 *
 * @param  array{0: array<string, mixed>, 1: array<string, mixed>}  $results
 */
function overlapped(array $results): bool
{
    $sorted = collect($results)->sortBy('locked_at')->values();
    [$first, $second] = [$sorted[0], $sorted[1]];

    return is_float($first['locked_at']) && is_float($second['first_lock_started_at'])
        && $second['first_lock_started_at'] < $first['locked_at'] + HOLD_MS / 1000;
}

/**
 * Set up and race; when the two did not overlap, reset the tables and try once
 * more, then fail. A race that never overlapped proves nothing.
 *
 * @param  Closure(): array{0: mixed, 1: array{0: array{0: string, 1: int}, 1: array{0: string, 1: int}}}  $prepare  returns [context, [opA, opB]]
 * @param  Closure(): void  $reset
 * @return array{0: mixed, 1: array{0: array<string, mixed>, 1: array<string, mixed>}}
 */
function raceOverlapping(Closure $prepare, Closure $reset): array
{
    foreach ([1, 2] as $attempt) {
        [$context, [$a, $b]] = $prepare();
        $results = race($a, $b);

        if (overlapped($results)) {
            return [$context, $results];
        }

        $reset();
        W::boot();
    }

    test()->fail('The two wallet-op processes did not overlap in two attempts: '.json_encode($results));
}

/**
 * The second process obtained the wallet locks only after the first one held
 * them for HOLD_MS: the two really overlapped and the second waited.
 *
 * @param  array{0: array<string, mixed>, 1: array<string, mixed>}  $results
 */
function expectSecondWaited(array $results): void
{
    $times = collect($results)->pluck('locked_at')->sort()->values()->all();

    expect($times)->each->toBeFloat()
        ->and($times[1] - $times[0])->toBeGreaterThanOrEqual(HOLD_MS / 1000 * 0.9);
}

it('never overspends when two processes lock two tasks against one balance', function () {
    [$poster, $results] = raceOverlapping(function () {
        $poster = W::user();
        W::fund($poster, 300);

        return [$poster, [['lock', W::task($poster, 200)->id], ['lock', W::task($poster, 200)->id]]];
    }, fn () => $this->truncateTablesForAllConnections());

    $codes = collect($results)->map(fn ($r) => $r['ok'] ? 'OK' : $r['code'])->sort()->values()->all();
    $wallet = W::wallet($poster);

    expectSecondWaited($results);
    expect($codes)->toBe(['INSUFFICIENT_POINTS', 'OK'])
        ->and($wallet->available)->toBe(100)
        ->and($wallet->locked)->toBe(200)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->distinct()->count('group_ulid'))->toBe(1)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->count())->toBe(2)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(3);

it('pays out once when two processes release the same task', function () {
    [$task, $results] = raceOverlapping(function () {
        $task = W::lockedTask(200);

        return [$task, [['release', $task->id], ['release', $task->id]]];
    }, fn () => $this->truncateTablesForAllConnections());
    $platform = W::platform();

    $replayed = collect($results)->map(fn ($r) => $r['ok'] ? ($r['replayed'] ? 'replayed' : 'fresh') : $r['code'])->sort()->values()->all();

    expectSecondWaited($results);
    expect($replayed)->toBe(['fresh', 'replayed'])
        ->and($results[0]['group'])->toBe($results[1]['group'])
        ->and(LedgerEntry::query()->where('type', 'task_payout')->count())->toBe(1)
        ->and(W::wallet($task->worker_id)->available)->toBe(190)
        ->and(W::wallet($platform)->available)->toBe(10)
        ->and(W::wallet($task->poster_id)->locked)->toBe(0)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(3);

it('replays inside an outer transaction whose snapshot missed a concurrent settlement (:dataset)', function (bool $otherEscrow) {
    $task = W::lockedTask(200, extraFunds: $otherEscrow ? 200 : 0);

    if ($otherEscrow) {
        // The poster's locked bucket still covers the release, so the stale call gets to the insert.
        W::service()->lockForTask(W::task($task->poster, 200, W::user()));
    }

    // beforeExecuting also sees the insert that fails on the duplicate key.
    $statements = [];
    DB::beforeExecuting(function (string $sql) use (&$statements) {
        $statements[] = strtolower($sql);
    });

    DB::beginTransaction();

    try {
        LedgerEntry::query()->count(); // the outer transaction's snapshot starts here

        $child = walletOp(['release', (string) $task->id]);
        $child->setInput("GO\n");
        $child->run();
        $fresh = walletOpResult($child);

        $group = W::service()->releaseToWorker($task);
    } finally {
        DB::rollBack();
    }

    $sql = implode("\n", $statements);

    expect($fresh['ok'])->toBeTrue()
        ->and($fresh['replayed'])->toBeFalse()
        ->and($group->replayed)->toBeTrue()
        ->and($group->groupUlid)->toBe($fresh['group'])
        ->and($sql)->toContain('lock in share mode')
        ->and(str_contains($sql, 'insert into `ledger_entries`'))->toBe($otherEscrow)
        ->and(LedgerEntry::query()->where('type', 'task_payout')->count())->toBe(1)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->with([
    'balance check fails on the stale snapshot' => false,
    'insert hits the duplicate key' => true,
]);

it('audits in its own consistent read-only snapshot outside a transaction', function () {
    W::lockedTask(200);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = $query->sql;
    });

    expect(DB::transactionLevel())->toBe(0)
        ->and(app(LedgerAuditor::class)->check())->toBe([])
        ->and($statements)->toContain('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')
        ->and(end($statements))->toBe('COMMIT');

    $this->artisan('ledger:check')->assertExitCode(0);
});

it('starts each concurrency test from truncated tables on the testing database', function () {
    expect((string) config('database.connections.'.config('database.default').'.database'))->toEndWith('_testing')
        ->and(Task::query()->count())->toBe(0);
});

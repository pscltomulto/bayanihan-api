<?php

/*
|--------------------------------------------------------------------------
| Test-only wallet operation runner (used by tests/Concurrency)
|--------------------------------------------------------------------------
|
| Boots the application in its own PHP process (so it has its own database
| connection) and runs one WalletService call, to prove row locking under
| real concurrency. Not production code: it lives under tests/ and refuses
| to run unless APP_ENV=testing and the database name ends in _testing.
|
| Usage (WalletService derives the keys):
|   php tests/Support/wallet-op.php lock    {taskId} [startAt]
|   php tests/Support/wallet-op.php release {taskId} [startAt]
|
| startAt is a unix timestamp (float); the process sleeps until then so both
| processes hit the database at the same moment.
|
| WALLET_OP_HOLD_MS (test-only) keeps the wallet locks that many milliseconds
| after the SELECT ... FOR UPDATE on wallets returns, so a racing process has
| to wait; locked_at is the time the locks were obtained.
|
| Prints one JSON line and exits 0 for a result or a domain exception:
|   {"ok":true,"group":"01J...","replayed":false,"locked_at":1761200000.123}
|   {"ok":false,"code":"INSUFFICIENT_POINTS","locked_at":1761200000.456}
| Any other error prints {"ok":false,"code":"ERROR","message":"..."} and exits 2.
*/

use App\Exceptions\Domain\DomainException;
use App\Models\Task;
use App\Services\WalletService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');

if (! $app->environment('testing') || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Refusing to run outside the testing environment/database [{$database}].\n");
    exit(3);
}

[, $op, $taskId] = array_pad($argv, 3, null);
$startAt = isset($argv[3]) ? (float) $argv[3] : null;
$holdMs = (int) getenv('WALLET_OP_HOLD_MS');
$lockedAt = null;

DB::listen(function (QueryExecuted $query) use ($holdMs, &$lockedAt) {
    $sql = strtolower($query->sql);

    if ($lockedAt === null && str_contains($sql, 'from `wallets`') && str_contains($sql, 'for update')) {
        $lockedAt = microtime(true);
        usleep($holdMs * 1000);
    }
});

try {
    $task = Task::query()->findOrFail((int) $taskId);
    $service = $app->make(WalletService::class);

    if ($startAt !== null) {
        while (microtime(true) < $startAt) {
            usleep(500);
        }
    }

    $group = match ($op) {
        'lock' => $service->lockForTask($task),
        'release' => $service->releaseToWorker($task),
        default => throw new InvalidArgumentException("Unknown op [{$op}]."),
    };

    echo json_encode(['ok' => true, 'group' => $group->groupUlid, 'replayed' => $group->replayed, 'locked_at' => $lockedAt]), PHP_EOL;
    exit(0);
} catch (DomainException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode(), 'locked_at' => $lockedAt]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
    exit(2);
}

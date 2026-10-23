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
| Usage:
|   php tests/Support/wallet-op.php lock    {taskId} {key} [startAt]
|   php tests/Support/wallet-op.php release {taskId} {key} [startAt]
|
| startAt is a unix timestamp (float); the process sleeps until then so both
| processes hit the database at the same moment.
|
| Prints one JSON line and exits 0 for a result or a domain exception:
|   {"ok":true,"group":"01J...","replayed":false}
|   {"ok":false,"code":"INSUFFICIENT_POINTS"}
| Any other error prints {"ok":false,"code":"ERROR","message":"..."} and exits 2.
*/

use App\Exceptions\Domain\DomainException;
use App\Models\Task;
use App\Services\WalletService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');

if (! $app->environment('testing') || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Refusing to run outside the testing environment/database [{$database}].\n");
    exit(3);
}

[, $op, $taskId, $key] = array_pad($argv, 4, null);
$startAt = isset($argv[4]) ? (float) $argv[4] : null;

try {
    $task = Task::query()->findOrFail((int) $taskId);
    $service = $app->make(WalletService::class);

    if ($startAt !== null) {
        while (microtime(true) < $startAt) {
            usleep(500);
        }
    }

    $group = match ($op) {
        'lock' => $service->lockForTask($task, (string) $key),
        'release' => $service->releaseToWorker($task, (string) $key),
        default => throw new InvalidArgumentException("Unknown op [{$op}]."),
    };

    echo json_encode(['ok' => true, 'group' => $group->groupUlid, 'replayed' => $group->replayed]), PHP_EOL;
    exit(0);
} catch (DomainException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode()]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
    exit(2);
}

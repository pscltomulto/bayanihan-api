<?php

/*
|--------------------------------------------------------------------------
| Test-only task request runner (used by tests/Concurrency)
|--------------------------------------------------------------------------
|
| Boots the application in its own PHP process (its own database connection)
| and sends one real API request through the HTTP kernel, to prove the row
| locks of posting and cancelling under real concurrency. Refuses to run
| unless APP_ENV=testing and the database name ends in _testing.
|
| Usage:
|   php tests/Support/task-op.php post   {sanctumToken} {base64 JSON body} {Idempotency-Key}
|   php tests/Support/task-op.php cancel {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php apply {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php withdraw-application {sanctumToken} {applicationUlid}
|   php tests/Support/task-op.php accept {sanctumToken} {applicationUlid}
|   php tests/Support/task-op.php shortlist {sanctumToken} {applicationUlid} {base64 JSON body}
|   php tests/Support/task-op.php message {sanctumToken} {applicationUlid} {base64 JSON body}
|   php tests/Support/task-op.php withdraw-task {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php standing-penalise - {userId}
|   php tests/Support/task-op.php standing-reward - {userId}
|
| The standing ops call StandingService inside one transaction, with no request:
| their first locking statement is the UPDATE of user_stats, which is the row
| lock the racing processes must queue on.
|
| Barrier: once booted, the process prints READY and waits for a line (GO) on
| STDIN, so the parent releases every racer at the same moment.
|
| TASK_OP_HOLD_MS (test-only) keeps the first row lock of the request that many
| milliseconds after its SELECT ... FOR UPDATE returns, so racing processes
| have to wait. first_lock_started_at is when that query was sent, locked_at
| when it returned with the lock.
|
| Prints one JSON line and exits 0:
|   {"ok":true,"status":201,"code":null,"ulid":"01J...","go_at":...,"first_lock_started_at":...,"locked_at":...}
|   {"ok":false,"status":409,"code":"INSUFFICIENT_POINTS","ulid":null,...}
| Any other error prints {"ok":false,"code":"ERROR","message":"..."} and exits 2.
*/

use App\Enums\StandingReason;
use App\Services\StandingService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');

if (! $app->environment('testing') || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Refusing to run outside the testing environment/database [{$database}].\n");
    exit(3);
}

[, $op, $token, $arg, $key] = array_pad($argv, 5, null);
$holdMs = (int) getenv('TASK_OP_HOLD_MS');
$firstLockStartedAt = null;
$lockedAt = null;
$goAt = null;

$isLock = static fn (string $sql): bool => str_contains(strtolower($sql), 'for update')
    || (str_starts_with($op ?? '', 'standing-') && preg_match('/^\s*update\s+`?user_stats`?\s/i', $sql) === 1);

DB::beforeExecuting(function (string $sql) use (&$firstLockStartedAt, $isLock) {
    if ($firstLockStartedAt === null && $isLock($sql)) {
        $firstLockStartedAt = microtime(true);
    }
});

DB::listen(function (QueryExecuted $query) use ($holdMs, &$lockedAt, $isLock) {
    if ($lockedAt === null && $isLock($query->sql)) {
        $lockedAt = microtime(true);
        usleep($holdMs * 1000);
    }
});

try {
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}", 'REMOTE_ADDR' => '127.0.0.1'];

    $request = match ($op) {
        'post' => Request::create('/api/v1/tasks', 'POST', [], [], [], $server + ['HTTP_IDEMPOTENCY_KEY' => (string) $key], (string) base64_decode((string) $arg)),
        'cancel' => Request::create("/api/v1/tasks/{$arg}/cancel", 'POST', [], [], [], $server),
        'apply' => Request::create("/api/v1/tasks/{$arg}/applications", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'withdraw-application' => Request::create("/api/v1/applications/{$arg}", 'DELETE', [], [], [], $server),
        'accept' => Request::create("/api/v1/applications/{$arg}/accept", 'POST', [], [], [], $server),
        'shortlist' => Request::create("/api/v1/applications/{$arg}/shortlist", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'message' => Request::create("/api/v1/applications/{$arg}/messages", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'withdraw-task' => Request::create("/api/v1/tasks/{$arg}/withdraw", 'POST', [], [], [], $server),
        'standing-penalise', 'standing-reward' => null,
        default => throw new InvalidArgumentException("Unknown op [{$op}]."),
    };

    echo 'READY', PHP_EOL;
    fgets(STDIN);
    $goAt = microtime(true);

    $value = null;

    if ($request === null) {
        $standing = $app->make(StandingService::class);
        $value = DB::transaction(fn () => $op === 'standing-penalise'
            ? $standing->penalise((int) $arg, StandingReason::WorkerDropout)
            : $standing->reward((int) $arg));
        $body = [];
        $status = 200;
    } else {
        $response = $app->make(HttpKernel::class)->handle($request);
        $body = json_decode((string) $response->getContent(), true) ?: [];
        $status = $response->getStatusCode();
    }

    echo json_encode([
        'ok' => $status < 300,
        'status' => $status,
        'code' => $body['code'] ?? null,
        'ulid' => $body['data']['ulid'] ?? null,
        'value' => $value,
        'go_at' => $goAt,
        'first_lock_started_at' => $firstLockStartedAt,
        'locked_at' => $lockedAt,
    ]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
    exit(2);
}

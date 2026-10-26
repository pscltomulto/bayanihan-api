<?php

/*
|--------------------------------------------------------------------------
| Test-only OTP request runner (used by tests/Concurrency)
|--------------------------------------------------------------------------
|
| Boots the application in its own PHP process and runs one
| OtpService::request() call, so several processes can race on the same
| rate-limit keys in a shared cache store (the database store). Refuses to run
| unless APP_ENV=testing and the database name ends in _testing.
|
| Usage: php tests/Support/otp-op.php {phone} {deviceId} {ip}
|
| Barrier: once booted, the process prints READY and waits for a line (GO) on
| STDIN, so the parent releases every racer at the same moment.
|
| Prints one JSON line and exits 0: {"ok":true} or {"ok":false,"status":429}.
| Any other error prints {"ok":false,"code":"ERROR","message":"..."} and exits 2.
*/

use App\Services\OtpService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');

if (! $app->environment('testing') || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Refusing to run outside the testing environment/database [{$database}].\n");
    exit(3);
}

[, $phone, $device, $ip] = array_pad($argv, 4, null);

try {
    $service = $app->make(OtpService::class);

    echo 'READY', PHP_EOL;
    fgets(STDIN);

    $service->request((string) $phone, (string) $device, (string) $ip);

    echo json_encode(['ok' => true]), PHP_EOL;
    exit(0);
} catch (ThrottleRequestsException $e) {
    echo json_encode(['ok' => false, 'status' => $e->getStatusCode()]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
    exit(2);
}

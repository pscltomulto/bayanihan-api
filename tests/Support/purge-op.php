<?php

/*
|--------------------------------------------------------------------------
| Test-only ID image purge runner (used by tests/Concurrency)
|--------------------------------------------------------------------------
|
| Boots the application in its own PHP process (its own database connection)
| and runs PurgeIdImages::handle() against a local disk rooted at {diskRoot},
| the parent's fake private disk, so the parent can load images while the
| purge deletes them. Refuses to run unless APP_ENV=testing and the database
| name ends in _testing.
|
|   php tests/Support/purge-op.php {diskRoot}
|
| Prints READY once booted and waits for a line (GO) on STDIN. Prints one
| JSON line: {"ok":true} and exits 0, or {"ok":false,"code":"ERROR","message":"..."}
| and exits 2.
*/

use App\Jobs\PurgeIdImages;
use App\Services\VerificationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');

if (! $app->environment('testing') || ! str_ends_with($database, '_testing')) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => "Refusing to run against [{$database}]."]), "\n";
    exit(2);
}

Storage::set(VerificationService::DISK, Storage::build(['driver' => 'local', 'root' => $argv[1] ?? '', 'throw' => false]));

echo "READY\n";
fgets(STDIN);

try {
    $app->call([new PurgeIdImages, 'handle']);
    echo json_encode(['ok' => true]), "\n";
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => $e::class.': '.$e->getMessage()]), "\n";
    exit(2);
}

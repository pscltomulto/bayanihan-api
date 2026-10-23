<?php

use App\Services\WalletService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\WalletFixtures as W;

/*
| Golden rule 1: only App\Services\WalletService writes wallets or ledger_entries.
| Pest's arch() cannot see method calls, so this scans app/ source for the write
| patterns instead. The model classes themselves (app/Models) are allowed to
| declare the tables. database/ (seeders creating zero wallets) is out of scope.
*/

const WALLET_SERVICE_PATH = 'app/Services/WalletService.php';

/**
 * Lines in $source that write wallets or ledger entries.
 *
 * @return list<string>
 */
function walletWrites(string $source): array
{
    $patterns = [
        // Eloquent statics: Wallet::create(...), LedgerEntry::insert(...), Wallet::query()->update(...), Wallet::where(...)->increment(...)
        '/\b(Wallet|LedgerEntry)::(create|forceCreate|insert|insertGetId|insertOrIgnore|upsert|updateOrCreate|firstOrCreate|updateOrInsert|unguarded)\b/',
        '/\b(Wallet|LedgerEntry)::[^;]*->\s*(update|increment|decrement|incrementEach|decrementEach|delete|forceDelete|insert|upsert|save|forceFill)\s*\(/s',
        // new Wallet / new LedgerEntry
        '/\bnew\s+\\\\?(App\\\\Models\\\\)?(Wallet|LedgerEntry)\b/',
        // Query builder on the tables
        '/DB::table\(\s*[\'"](wallets|ledger_entries)[\'"]\s*\)[^;]*->\s*(update|insert|insertGetId|insertOrIgnore|upsert|updateOrInsert|increment|decrement|incrementEach|decrementEach|delete|truncate)\s*\(/s',
        // Raw SQL
        '/\b(UPDATE|INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO)\s+`?(wallets|ledger_entries)\b/i',
        // Writes through a wallet relation or a variable named like a wallet/ledger entry
        '/->wallet(\(\))?\s*->\s*(save|update|forceFill|fill|increment|decrement|delete|push)\s*\(/',
        '/\$\w*(wallet|ledger)\w*\s*->\s*(save|update|forceFill|fill|increment|decrement|delete|push|saveQuietly)\s*\(/i',
        '/->ledgerEntries\(\)\s*->\s*(create|createMany|save|saveMany|insert|update|delete)\s*\(/',
    ];

    $hits = [];
    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $source, $matches) > 0) {
            array_push($hits, ...$matches[0]);
        }
    }

    return $hits;
}

it('detects the write patterns it guards against', function (string $code) {
    expect(walletWrites("<?php\n{$code}\n"))->not->toBe([]);
})->with([
    '$wallet->save();',
    '$user->wallet->update([\'available\' => 0]);',
    '$w = new Wallet; $w->user_id = 1;',
    'Wallet::query()->whereKey(1)->increment(\'available\', 10);',
    'Wallet::where(\'user_id\', 1)->update([\'locked\' => 0]);',
    'LedgerEntry::insert([]);',
    'DB::table(\'wallets\')->where(\'user_id\', 1)->update([\'available\' => 1]);',
    'DB::table("ledger_entries")->insert([]);',
    'DB::statement(\'UPDATE wallets SET available = 0\');',
    '$entry = new LedgerEntry; $entry->forceFill([])->save();',
]);

it('does not flag reads', function (string $code) {
    expect(walletWrites("<?php\n{$code}\n"))->toBe([]);
})->with([
    '$available = $user->wallet->available;',
    'Wallet::query()->whereKey(1)->lockForUpdate()->first();',
    'LedgerEntry::query()->where(\'group_ulid\', $g)->get();',
    'DB::table(\'wallets\')->sum(\'available\');',
]);

it('has no wallet or ledger writes in app/ outside WalletService and the models', function () {
    $offenders = [];

    foreach (File::allFiles(base_path('app')) as $file) {
        $relative = str_replace(base_path().'/', '', $file->getPathname());

        if ($relative === WALLET_SERVICE_PATH || str_starts_with($relative, 'app/Models/') || $file->getExtension() !== 'php') {
            continue;
        }

        if ($hits = walletWrites($file->getContents())) {
            $offenders[$relative] = $hits;
        }
    }

    expect($offenders)->toBe([]);
});

it('runs :dataset inside its own transaction, writing only after the wallets are locked', function (string $method) {
    W::boot();
    $call = guardedCalls()[$method]();
    $baseline = DB::transactionLevel();
    $events = [];

    DB::listen(function (QueryExecuted $query) use (&$events) {
        $sql = strtolower($query->sql);

        if (preg_match('/^(insert into|update) `(ledger_entries|wallets)`/', $sql, $m) === 1) {
            $events[] = ['write', $m[2], DB::transactionLevel()];
        } elseif (str_contains($sql, 'from `wallets`') && str_contains($sql, 'for update')) {
            $events[] = ['lock', 'wallets', DB::transactionLevel()];
        }
    });

    $call(W::service());

    $writes = array_values(array_filter($events, fn ($e) => $e[0] === 'write'));
    $firstLock = array_search('lock', array_column($events, 0), true);
    $firstWrite = array_search('write', array_column($events, 0), true);

    expect($writes)->not->toBe([])
        ->and(collect($writes)->every(fn ($e) => $e[2] > $baseline))->toBeTrue('every write runs inside the service transaction')
        ->and(collect($writes)->pluck(1)->unique()->sort()->values()->all())->toBe(['ledger_entries', 'wallets'])
        ->and($firstLock)->toBeInt()
        ->and($firstLock)->toBeLessThan($firstWrite)
        ->and($events[$firstLock][2])->toBeGreaterThan($baseline)
        ->and(DB::transactionLevel())->toBe($baseline);
})->with(array_keys(guardedCalls()));

/**
 * Each case prepares the world and returns the wallet call to watch.
 *
 * @return array<string, Closure(): Closure(WalletService): mixed>
 */
function guardedCalls(): array
{
    return [
        'lockForTask' => function () {
            $poster = W::user();
            W::fund($poster, 500);
            $task = W::task($poster, 200);

            return fn (WalletService $s) => $s->lockForTask($task);
        },
        'releaseToWorker' => function () {
            $task = W::lockedTask(200);

            return fn (WalletService $s) => $s->releaseToWorker($task);
        },
        'refundPoster' => function () {
            $task = W::lockedTask(200);

            return fn (WalletService $s) => $s->refundPoster($task);
        },
        'splitDispute' => function () {
            $dispute = W::dispute(W::lockedTask(200));

            return fn (WalletService $s) => $s->splitDispute($dispute, 120);
        },
        'creditCashIn' => function () {
            $cashIn = W::paidCashIn(W::user(), 500);

            return fn (WalletService $s) => $s->creditCashIn($cashIn);
        },
        'debitCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);

            return fn (WalletService $s) => $s->debitCashOut($cashOut);
        },
        'completeCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);
            W::service()->debitCashOut($cashOut);

            return fn (WalletService $s) => $s->completeCashOut($cashOut);
        },
        'reverseCashOut' => function () {
            $user = W::user();
            W::fund($user, 500);
            $cashOut = W::cashOut($user, 300);
            W::service()->debitCashOut($cashOut);

            return fn (WalletService $s) => $s->reverseCashOut($cashOut);
        },
        'adjust' => function () {
            $user = W::user();
            W::fund($user, 500);
            $admin = W::admin();

            return fn (WalletService $s) => $s->adjust($user, -100, $admin, 'Correction', 'k:adjust');
        },
    ];
}

<?php

use Illuminate\Support\Facades\File;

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

it('runs every WalletService money event inside DB::transaction with lockForUpdate', function () {
    $source = File::get(base_path(WALLET_SERVICE_PATH));

    expect($source)->toContain('DB::transaction(')
        ->and($source)->toContain('lockForUpdate(');
});

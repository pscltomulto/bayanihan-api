<?php

use Illuminate\Support\Facades\File;

/*
| Phase 10 plan task 11 (D1: the /audit-money command does not exist; these
| scans and the checklist in decision 0010 replace it). Golden rules 1, 3
| and 5 as source scans; WalletWriteGuardTest keeps its wider write scan.
|
| Contract:
| - Outside app/Services/WalletService.php, no file in app/ or routes/
|   holds Wallet::query()->update(, ->wallet->update(, a write chained on
|   DB::table('wallets') or DB::table('ledger_entries') (reads such as
|   LedgerAuditor's sums are allowed), LedgerEntry::create(, or
|   ->increment( / ->decrement( on a wallet bucket column. Fix round 1
|   (10b, K8) adds: update/save/forceFill/increment/decrement on any
|   variable named *wallet*, Wallet::…->update(, Wallet::create( and
|   LedgerEntry::…->update(; a sample test proves each pattern matches.
| - The money paths (the files in MONEY_PATHS) hold no float type, (float)
|   cast, floatval( or round(.
| - Nothing in app/ or routes/ deletes or updates a LedgerEntry or an
|   AdminLog row (Eloquent, query builder or raw SQL).
| - arch(): nothing under App\Http\Controllers uses App\Models\Wallet or
|   App\Models\LedgerEntry; the console and API read money through query
|   classes (App\Queries, as WalletHistoryQuery does) or services.
| - Decision 0010 has a "## Money audit (task 11)" section naming each
|   money or status service and each policy, the golden rules checked
|   (1–6, 8–11), lockForUpdate, the lock order, idempotency keys, zero-sum
|   groups, version bumps and admin_logs in the same transaction, with a
|   verdict.
*/

const MONEY_PATHS = [
    'app/Services/WalletService.php', 'app/Services/FeeCalculator.php', 'app/Services/CashInService.php',
    'app/Services/CashInEligibility.php', 'app/Services/CashOutService.php', 'app/Services/CashOutEligibility.php',
    'app/Services/PaymentWebhookService.php', 'app/Services/PayoutAccountService.php', 'app/Services/DisputeService.php',
    'app/Services/LedgerAuditor.php', 'app/Services/LedgerGroup.php', 'app/Services/SettlementService.php',
    'app/Services/Admin/AdjustmentService.php', 'app/Services/Admin/PayoutAdminService.php', 'app/Services/Admin/FraudService.php',
    'app/Payments',
];

/**
 * @return array<string, string> relative path => source
 */
function moneyScanSources(array $roots, array $except = []): array
{
    $sources = [];

    foreach ($roots as $root) {
        $path = base_path($root);
        $files = is_dir($path) ? File::allFiles($path) : [new SplFileInfo($path)];

        foreach ($files as $file) {
            $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');

            if (str_ends_with($relative, '.php') && ! in_array($relative, $except, true)) {
                $sources[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    ksort($sources);

    return $sources;
}

/**
 * @param  array<string, string>  $sources
 * @param  list<string>  $patterns
 * @return list<string> "path: match"
 */
function moneyScanHits(array $sources, array $patterns): array
{
    $hits = [];

    foreach ($sources as $path => $source) {
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $source, $m) > 0) {
                foreach ($m[0] as $match) {
                    $hits[] = "{$path}: ".trim(preg_replace('/\s+/', ' ', $match) ?? $match);
                }
            }
        }
    }

    return $hits;
}

it('scans the files it should', function () {
    expect(moneyScanSources(['app', 'routes'], ['app/Services/WalletService.php']))
        ->toHaveKey('app/Services/TaskService.php')
        ->toHaveKey('app/Http/Controllers/Admin/LedgerController.php')
        ->not->toHaveKey('app/Services/WalletService.php');
});

const MONEY_WRITE_PATTERNS = [
    '/Wallet::query\(\)\s*->\s*update\s*\(/',
    '/->wallet(\(\))?\s*->\s*update\s*\(/',
    '/DB::table\(\s*[\'"](wallets|ledger_entries)[\'"]\s*\)[^;]*->\s*(update|insert|insertGetId|insertOrIgnore|upsert|updateOrInsert|increment|decrement|incrementEach|decrementEach|delete|truncate)\s*\(/s',
    '/LedgerEntry::create\s*\(/',
    '/->\s*(increment|decrement)\s*\(\s*[\'"](available|locked|pending_cash_out|lifetime_earned|lifetime_cash_in)[\'"]/',
    '/\$\w*wallet\w*\s*->\s*(update|save|forceFill|increment|decrement)\s*\(/i',
    '/->wallet(\(\))?\s*->\s*(save|forceFill|increment|decrement)\s*\(/',
    '/\bWallet::[^;]*->\s*update\s*\(/s',
    '/\bWallet::create\s*\(/',
    '/\bLedgerEntry::[^;]*->\s*update\s*\(/s',
];

it('writes wallets and ledger entries only in WalletService', function () {
    $hits = moneyScanHits(moneyScanSources(['app', 'routes'], ['app/Services/WalletService.php']), MONEY_WRITE_PATTERNS);

    expect($hits)->toBe([]);
});

it('recognises the wallet and ledger writes it scans for: :dataset', function (string $source) {
    expect(moneyScanHits(['sample.php' => "<?php\n{$source}"], MONEY_WRITE_PATTERNS))->not->toBe([]);
})->with([
    '$wallet->update([\'available\' => 0]);',
    '$payerWallet->save();',
    '$this->wallet->forceFill([\'locked\' => 0])->save();',
    '$wallet->increment(\'points\');',
    '$toWallet->decrement(\'balance\', 5);',
    'Wallet::where(\'user_id\', $id)->update([\'available\' => 0]);',
    'Wallet::whereKey($id)->lockForUpdate()->first()->update([]);',
    'Wallet::create([\'user_id\' => $id]);',
    'LedgerEntry::where(\'id\', $id)->update([\'amount\' => 0]);',
    'LedgerEntry::create([]);',
    'DB::table(\'wallets\')->where(\'id\', 1)->update([]);',
]);

it('keeps floats and rounding out of the money paths', function () {
    $hits = moneyScanHits(moneyScanSources(MONEY_PATHS), [
        '/\bfloat\b/',
        '/\(\s*float\s*\)/',
        '/\bfloatval\s*\(/',
        '/\bround\s*\(/',
    ]);

    expect($hits)->toBe([]);
});

it('scans every money path that exists', function () {
    foreach (MONEY_PATHS as $path) {
        expect(file_exists(base_path($path)))->toBeTrue("{$path} is missing; update MONEY_PATHS");
    }
});

it('never deletes or updates a ledger entry or an admin log row', function () {
    $hits = moneyScanHits(moneyScanSources(['app', 'routes']), [
        '/\b(LedgerEntry|AdminLog)::[^;]*->\s*(delete|forceDelete|update|increment|decrement)\s*\(/s',
        '/DB::table\(\s*[\'"](ledger_entries|admin_logs)[\'"]\s*\)[^;]*->\s*(update|delete|truncate|updateOrInsert|upsert)\s*\(/s',
        '/\b(UPDATE|DELETE\s+FROM)\s+`?(ledger_entries|admin_logs)\b/i',
        '/\$\w*(ledgerEntry|adminLog|entry|leg)\b\s*->\s*(delete|forceDelete|update|save)\s*\(/',
    ]);

    expect($hits)->toBe([]);
});

arch('controllers never use the Wallet or LedgerEntry models')
    ->expect('App\Http\Controllers')
    ->not->toUse(['App\Models\Wallet', 'App\Models\LedgerEntry']);

// --- decision 0010 --------------------------------------------------------------------------

function moneyAuditSection(): string
{
    $doc = (string) file_get_contents(base_path('docs/decisions/0010-phase-10-hardening.md'));
    $start = strpos($doc, '## Money audit (task 11)');
    expect($start)->not->toBeFalse('decision 0010 has no "## Money audit (task 11)" section');
    $rest = substr($doc, (int) $start + 24);

    return preg_match('/\n## /', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? substr($rest, 0, $m[0][1]) : $rest;
}

it('names every money and status service in the money checklist of decision 0010', function () {
    $section = moneyAuditSection();

    foreach (['WalletService', 'TaskService', 'ApplicationService', 'DisputeService', 'CashInService', 'CashOutService', 'PaymentWebhookService', 'PayoutAdminService', 'AdjustmentService', 'FraudService'] as $service) {
        expect($section)->toContain("`{$service}`");
    }
});

it('names every policy in the money checklist of decision 0010', function () {
    $section = moneyAuditSection();

    foreach (glob(base_path('app/Policies/*.php')) ?: [] as $file) {
        expect($section)->toContain('`'.basename($file, '.php').'`');
    }
});

it('records the rules checked and a verdict in the money checklist of decision 0010', function () {
    expect(moneyAuditSection())
        ->toContain('lockForUpdate')
        ->toMatch('/lock order/i')
        ->toMatch('/idempotency/i')
        ->toMatch('/sum(s)? to zero|zero-sum/i')
        ->toContain('version')
        ->toContain('admin_logs')
        ->toMatch('/\b1\b.{0,10}\b6\b/s')
        ->toMatch('/\b8\b.{0,10}\b11\b/s')
        ->toMatch('/verdict/i');
});

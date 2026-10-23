<?php

use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| db:grants proves the insert-only tables are enforced by MySQL itself
|--------------------------------------------------------------------------
|
| Needs a MySQL account that may CREATE USER / GRANT (the test DB runs as root),
| so it only runs when DB_GRANTS_TEST=1 (CI sets it). The conditional skip below
| is intentional: it is not a placeholder.
|
| Transactions: Feature tests inherit RefreshDatabase, which wraps each test in a
| transaction on the default Laravel connection. Rows written inside it would be
| invisible to the second connection (the restricted user), and the foreign keys
| of ledger_entries/admin_logs need committed parents. So instead of switching
| this file to DatabaseMigrations/DatabaseTruncation (which would collide with
| RefreshDatabase), all fixtures are written through a separate root PDO that
| autocommits, and removed again in afterEach together with the throwaway user.
|
| Contract for the executor: `php artisan db:grants --user=NAME --host=HOST` prints
| a SQL script made only of GRANT statements (and `--` comment lines) for the
| current database, one per table, without CREATE USER. ledger_entries and
| admin_logs get SELECT, INSERT only.
|
*/

const GRANTS_USER = 'bayanihan_grants_test';
const GRANTS_PASSWORD = 'secret';
const GRANTS_PHONE = '+639990000001';
const GRANTS_EMAIL = 'grants-test@example.test';

function grantsConnect(string $username, string $password): PDO
{
    $config = config('database.connections.'.config('database.default'));

    return new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function grantsRoot(): PDO
{
    $config = config('database.connections.'.config('database.default'));

    return grantsConnect($config['username'], (string) $config['password']);
}

function grantsApp(): PDO
{
    return grantsConnect(GRANTS_USER, GRANTS_PASSWORD);
}

function grantsCleanup(): void
{
    $root = grantsRoot();
    $userId = $root->query('SELECT id FROM users WHERE phone = '.$root->quote(GRANTS_PHONE))->fetchColumn();
    $adminId = $root->query('SELECT id FROM admin_users WHERE email = '.$root->quote(GRANTS_EMAIL))->fetchColumn();

    if ($userId !== false) {
        $root->exec("DELETE FROM ledger_entries WHERE wallet_user_id = {$userId}");
        $root->exec("DELETE FROM wallets WHERE user_id = {$userId}");
        $root->exec("DELETE FROM users WHERE id = {$userId}");
    }
    if ($adminId !== false) {
        $root->exec("DELETE FROM admin_logs WHERE admin_user_id = {$adminId}");
        $root->exec("DELETE FROM admin_users WHERE id = {$adminId}");
    }
    $root->exec("DELETE FROM categories WHERE `key` = 'grants_test_category'");
    $root->exec('DROP USER IF EXISTS '.$root->quote(GRANTS_USER)."@'%'");
}

/**
 * @return array{user_id: int, admin_id: int}
 */
function grantsFixtures(): array
{
    $root = grantsRoot();
    $now = now()->format('Y-m-d H:i:s');

    $root->exec("INSERT INTO users (ulid, phone, language, tier, status, created_at, updated_at)
        VALUES ('01JGRANTS00000000000000001', '".GRANTS_PHONE."', 'fil', 0, 'active', '$now', '$now')");
    $userId = (int) $root->lastInsertId();

    $root->exec("INSERT INTO wallets (user_id, available, locked, pending_cash_out, lifetime_earned, lifetime_cash_in, cash_out_frozen, version, updated_at)
        VALUES ($userId, 0, 0, 0, 0, 0, 0, 0, '$now')");

    $root->exec("INSERT INTO admin_users (name, email, password, role, active, created_at, updated_at)
        VALUES ('Grants Test', '".GRANTS_EMAIL."', 'x', 'owner', 1, '$now', '$now')");
    $adminId = (int) $root->lastInsertId();

    $root->exec("INSERT INTO categories (`key`, label_en, label_fil, icon, sort, active)
        VALUES ('grants_test_category', 'Grants', 'Grants', 'x', 99, 1)");

    return ['user_id' => $userId, 'admin_id' => $adminId];
}

function grantsApplyScript(string $script): void
{
    $root = grantsRoot();
    $lines = array_filter(explode("\n", $script), fn ($line) => ! str_starts_with(trim($line), '--'));
    $statements = array_filter(array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', implode("\n", $lines))));

    foreach ($statements as $statement) {
        $root->exec($statement);
    }
}

beforeEach(function () {
    if (! env('DB_GRANTS_TEST')) {
        return;
    }

    try {
        grantsCleanup();
        $root = grantsRoot();
        $root->exec('CREATE USER '.$root->quote(GRANTS_USER)."@'%' IDENTIFIED BY ".$root->quote(GRANTS_PASSWORD));

        $exit = Artisan::call('db:grants', ['--user' => GRANTS_USER, '--host' => '%']);
        expect($exit)->toBe(0);
        grantsApplyScript(Artisan::output());

        $this->fixtures = grantsFixtures();
    } catch (Throwable $e) {
        grantsCleanup();
        throw $e;
    }
});

afterEach(function () {
    if (! env('DB_GRANTS_TEST')) {
        return;
    }

    grantsCleanup();
});

/**
 * Run a statement as the restricted user and return [sqlstate, driver code], or null when it succeeded.
 *
 * @return array{string, int}|null
 */
function grantsDenial(string $sql): ?array
{
    try {
        grantsApp()->exec($sql);
    } catch (PDOException $e) {
        return [(string) $e->errorInfo[0], (int) $e->errorInfo[1]];
    }

    return null;
}

it('lets the app user insert and select ledger_entries', function () {
    $app = grantsApp();
    $now = now()->format('Y-m-d H:i:s');

    $app->exec("INSERT INTO ledger_entries (group_ulid, wallet_user_id, type, bucket, amount, balance_after, idempotency_key, created_at)
        VALUES ('01JGRANTS00000000000000002', {$this->fixtures['user_id']}, 'cash_in', 'available', 50, 50, 'grants-test:ledger', '$now')");

    $count = $app->query("SELECT COUNT(*) FROM ledger_entries WHERE idempotency_key = 'grants-test:ledger'")->fetchColumn();

    expect((int) $count)->toBe(1);
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('lets the app user insert and select admin_logs', function () {
    $app = grantsApp();
    $now = now()->format('Y-m-d H:i:s');

    $app->exec("INSERT INTO admin_logs (admin_user_id, role, action, subject_type, subject_id, reason, ip, created_at)
        VALUES ({$this->fixtures['admin_id']}, 'owner', 'user_note', 'user', {$this->fixtures['user_id']}, 'grants test', '127.0.0.1', '$now')");

    $count = $app->query("SELECT COUNT(*) FROM admin_logs WHERE admin_user_id = {$this->fixtures['admin_id']}")->fetchColumn();

    expect((int) $count)->toBe(1);
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('denies the app user :statement on :table with access denied', function (string $table, string $statement) {
    $root = grantsRoot();
    $now = now()->format('Y-m-d H:i:s');

    // Seed one row as root so the denied statement has something to act on.
    if ($table === 'ledger_entries') {
        $root->exec("INSERT INTO ledger_entries (group_ulid, wallet_user_id, type, bucket, amount, balance_after, idempotency_key, created_at)
            VALUES ('01JGRANTS00000000000000003', {$this->fixtures['user_id']}, 'cash_in', 'available', 50, 50, 'grants-test:denied', '$now')");
        $sql = $statement === 'UPDATE'
            ? "UPDATE ledger_entries SET reason = 'tampered' WHERE idempotency_key = 'grants-test:denied'"
            : "DELETE FROM ledger_entries WHERE idempotency_key = 'grants-test:denied'";
    } else {
        $root->exec("INSERT INTO admin_logs (admin_user_id, role, action, subject_type, subject_id, reason, ip, created_at)
            VALUES ({$this->fixtures['admin_id']}, 'owner', 'user_note', 'user', {$this->fixtures['user_id']}, 'seed', '127.0.0.1', '$now')");
        $sql = $statement === 'UPDATE'
            ? "UPDATE admin_logs SET reason = 'tampered' WHERE admin_user_id = {$this->fixtures['admin_id']}"
            : "DELETE FROM admin_logs WHERE admin_user_id = {$this->fixtures['admin_id']}";
    }

    expect(grantsDenial($sql))->toBe(['42000', 1142]);
})->with([
    'UPDATE ledger_entries' => ['ledger_entries', 'UPDATE'],
    'DELETE ledger_entries' => ['ledger_entries', 'DELETE'],
    'UPDATE admin_logs' => ['admin_logs', 'UPDATE'],
    'DELETE admin_logs' => ['admin_logs', 'DELETE'],
])->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('lets the app user update other tables such as categories', function () {
    expect(grantsDenial("UPDATE categories SET label_en = 'Changed' WHERE `key` = 'grants_test_category'"))->toBeNull();

    $label = grantsRoot()->query("SELECT label_en FROM categories WHERE `key` = 'grants_test_category'")->fetchColumn();

    expect($label)->toBe('Changed');
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('prints only GRANT statements and comments, never CREATE USER', function () {
    Artisan::call('db:grants', ['--user' => GRANTS_USER, '--host' => '%']);
    $statements = array_filter(
        array_map('trim', explode("\n", Artisan::output())),
        fn ($line) => $line !== '' && ! str_starts_with($line, '--'),
    );

    expect($statements)->not->toBeEmpty()
        ->and(collect($statements)->every(fn ($line) => str_starts_with(strtoupper($line), 'GRANT ') || ! preg_match('/^(CREATE|DROP|ALTER)\s/i', $line)))->toBeTrue()
        ->and(collect($statements)->contains(fn ($line) => preg_match('/^CREATE\s+USER/i', $line) === 1))->toBeFalse();
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

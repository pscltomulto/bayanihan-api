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
| Contract: `php artisan db:grants --user=NAME --host=HOST` prints a SQL script of
| `--` comment lines, exactly one leading `REVOKE ALL PRIVILEGES, GRANT OPTION`
| for the account (so a pre-existing database-wide or global grant cannot defeat
| the per-table ones; added after the phase-1 security review), then one GRANT
| per table of the current database, without CREATE USER. ledger_entries and
| admin_logs get SELECT, INSERT; wallets, cash_ins, cash_outs and
| payment_webhooks get no DELETE; migrations is SELECT only.
|
| The throwaway account is created for the exact host the server sees for the
| root test connection (USER()), with a random per-run password, rather than '%':
| 'localhost' locally, the Docker bridge address in CI.
|
*/

const GRANTS_USER = 'bayanihan_grants_test';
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
    return grantsConnect(GRANTS_USER, grantsPassword());
}

function grantsPassword(): string
{
    static $password;

    return $password ??= bin2hex(random_bytes(12));
}

/**
 * The host part MySQL derives for this client, so the throwaway account matches it exactly.
 */
function grantsHost(): string
{
    static $host;

    return $host ??= (string) grantsRoot()->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
}

function grantsAccount(): string
{
    return grantsRoot()->quote(GRANTS_USER).'@'.grantsRoot()->quote(grantsHost());
}

function grantsRunCommand(): string
{
    $exit = Artisan::call('db:grants', ['--user' => GRANTS_USER, '--host' => grantsHost()]);
    expect($exit)->toBe(0);

    return Artisan::output();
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
    $root->exec('DROP USER IF EXISTS '.grantsAccount());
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
        $root->exec('CREATE USER '.grantsAccount().' IDENTIFIED BY '.$root->quote(grantsPassword()));

        grantsApplyScript(grantsRunCommand());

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

it('prints one leading REVOKE, then only GRANT statements and comments, never CREATE USER', function () {
    $statements = array_values(array_filter(
        array_map('trim', explode("\n", grantsRunCommand())),
        fn ($line) => $line !== '' && ! str_starts_with($line, '--'),
    ));
    $revokes = collect($statements)->filter(fn ($line) => preg_match('/^REVOKE\s/i', $line) === 1);

    expect($statements)->not->toBeEmpty()
        ->and($statements[0])->toBe("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '".GRANTS_USER."'@'".grantsHost()."';")
        ->and($revokes)->toHaveCount(1)
        ->and(collect(array_slice($statements, 1))->every(fn ($line) => str_starts_with(strtoupper($line), 'GRANT ')))->toBeTrue()
        ->and(collect($statements)->contains(fn ($line) => preg_match('/^CREATE\s+USER/i', $line) === 1))->toBeFalse();
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('prints every statement line in the strict REVOKE / GRANT shape', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);

    $statements = array_values(array_filter(
        array_map('trim', explode("\n", Artisan::output())),
        fn ($line) => $line !== '' && ! str_starts_with($line, '--'),
    ));
    $shape = "/\\A(REVOKE ALL PRIVILEGES, GRANT OPTION FROM|GRANT (SELECT|SELECT, INSERT|SELECT, INSERT, UPDATE|SELECT, INSERT, UPDATE, DELETE) ON `[^`]+`\\.`[^`]+` TO) 'app_user'@'10\\.0\\.0\\.%';\\z/";

    expect($statements)->not->toBeEmpty();

    foreach ($statements as $line) {
        expect($line)->toMatch($shape);
    }
});

it('revokes a pre-existing :scope grant, so ledger_entries stays insert-only', function (string $scope) {
    $root = grantsRoot();
    $database = config('database.connections.'.config('database.default').'.database');
    $on = $scope === 'database-wide' ? "`{$database}`.*" : '*.*';

    $root->exec("GRANT ALL PRIVILEGES ON {$on} TO ".grantsAccount());
    expect(grantsDenial('UPDATE ledger_entries SET reason = reason WHERE 1 = 0'))->toBeNull();

    grantsApplyScript(grantsRunCommand());

    $now = now()->format('Y-m-d H:i:s');
    $root->exec("INSERT INTO ledger_entries (group_ulid, wallet_user_id, type, bucket, amount, balance_after, idempotency_key, created_at)
        VALUES ('01JGRANTS00000000000000004', {$this->fixtures['user_id']}, 'cash_in', 'available', 50, 50, 'grants-test:revoked', '$now')");

    expect(grantsDenial("UPDATE ledger_entries SET reason = 'tampered' WHERE idempotency_key = 'grants-test:revoked'"))->toBe(['42000', 1142])
        ->and(grantsDenial("DELETE FROM ledger_entries WHERE idempotency_key = 'grants-test:revoked'"))->toBe(['42000', 1142])
        ->and((int) $root->query("SELECT COUNT(*) FROM ledger_entries WHERE idempotency_key = 'grants-test:revoked' AND reason IS NULL")->fetchColumn())->toBe(1);
})->with(['database-wide', 'global'])->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('denies the app user :sql', function (string $sql) {
    expect(grantsDenial($sql))->toBe(['42000', 1142]);
})->with([
    'DELETE wallets' => 'DELETE FROM wallets WHERE 1 = 0',
    'DELETE cash_ins' => 'DELETE FROM cash_ins WHERE 1 = 0',
    'DELETE cash_outs' => 'DELETE FROM cash_outs WHERE 1 = 0',
    'DELETE payment_webhooks' => 'DELETE FROM payment_webhooks WHERE 1 = 0',
    'UPDATE migrations' => 'UPDATE migrations SET batch = batch WHERE 1 = 0',
    'INSERT migrations' => "INSERT INTO migrations (migration, batch) SELECT 'x', 1 FROM DUAL WHERE 1 = 0",
    'DELETE migrations' => 'DELETE FROM migrations WHERE 1 = 0',
])->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('lets the app user update wallets and read migrations', function () {
    expect(grantsDenial("UPDATE wallets SET version = version WHERE user_id = {$this->fixtures['user_id']}"))->toBeNull()
        ->and((int) grantsApp()->query('SELECT COUNT(*) FROM migrations')->fetchColumn())->toBeGreaterThan(0);
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('warns when the database has no migrations table', function () {
    config(['database.connections.grants_mysql_schema' => array_merge(config('database.connections.'.config('database.default')), ['database' => 'mysql'])]);

    $exit = Artisan::call('db:grants', ['--user' => 'app', '--host' => '%', '--database' => 'grants_mysql_schema']);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('-- WARNING:')->toContain('no migrations table');
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

// ---------------------------------------------------------------------------
// Option validation and connection choice (no throwaway MySQL user needed)
// ---------------------------------------------------------------------------

it('rejects a --:option with a trailing newline', function (string $option) {
    $options = ['--user' => 'app', '--host' => '%'];
    $options["--{$option}"] .= "\n";

    expect(Artisan::call('db:grants', $options))->toBe(1)
        ->and(Artisan::output())->not->toContain('GRANT ');
})->with(['user', 'host']);

it('reads the tables from the --database connection', function () {
    $connection = config('database.default');
    $database = config("database.connections.{$connection}.database");

    expect(Artisan::call('db:grants', ['--user' => 'app', '--host' => '%', '--database' => $connection]))->toBe(0)
        ->and(Artisan::output())->toContain("GRANT SELECT, INSERT ON `{$database}`.`ledger_entries` TO 'app'@'%';");
});

it('refuses a database without tables instead of printing a lone REVOKE', function () {
    config(['database.connections.grants_no_tables' => array_merge(config('database.connections.'.config('database.default')), ['database' => 'information_schema'])]);

    expect(Artisan::call('db:grants', ['--user' => 'app', '--host' => '%', '--database' => 'grants_no_tables']))->toBe(1)
        ->and(Artisan::output())->not->toContain('REVOKE');
});

<?php

use App\Models\Concerns\InsertOnly;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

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
| for the account, then `SET DEFAULT ROLE NONE` and one `REVOKE `role`@`host``
| per MySQL 8 role granted to it (so a pre-existing database-wide, global or role
| grant cannot defeat the per-table ones; added after the phase-1 security
| reviews), then one GRANT per table of the current database, without CREATE USER. The table of
| every model using InsertOnly (ledger_entries, admin_logs, consents) gets SELECT, INSERT; wallets, cash_ins, cash_outs and
| payment_webhooks get no DELETE; migrations is SELECT only.
|
| The throwaway account is created for the exact host the server sees for the
| root test connection (USER()), with a random per-run password, rather than '%':
| 'localhost' locally, the Docker bridge address in CI.
|
*/

const GRANTS_USER = 'bayanihan_grants_test';
const GRANTS_ROLE = 'bayanihan_grants_test_role';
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
        $root->exec("DELETE FROM consents WHERE user_id = {$userId}");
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
    $root->exec('DROP ROLE IF EXISTS '.$root->quote(GRANTS_ROLE)."@'%'");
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
    } elseif ($table === 'consents') {
        $root->exec("INSERT INTO consents (user_id, kind, version, accepted_at)
            VALUES ({$this->fixtures['user_id']}, 'terms', '2026-12-01', '$now')");
        $sql = $statement === 'UPDATE'
            ? "UPDATE consents SET version = 'tampered' WHERE user_id = {$this->fixtures['user_id']}"
            : "DELETE FROM consents WHERE user_id = {$this->fixtures['user_id']}";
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
    'UPDATE consents' => ['consents', 'UPDATE'],
    'DELETE consents' => ['consents', 'DELETE'],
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
    $revokeAll = collect($statements)->filter(fn ($line) => preg_match('/^REVOKE ALL\s/i', $line) === 1);
    $account = "'".GRANTS_USER."'@'".grantsHost()."'";

    expect($statements)->not->toBeEmpty()
        ->and($statements[0])->toBe("REVOKE ALL PRIVILEGES, GRANT OPTION FROM {$account};")
        ->and($statements[1])->toBe("SET DEFAULT ROLE NONE TO {$account};")
        ->and($revokeAll)->toHaveCount(1)
        ->and(collect(array_slice($statements, 2))->every(fn ($line) => str_starts_with(strtoupper($line), 'GRANT ')))->toBeTrue()
        ->and(collect($statements)->contains(fn ($line) => preg_match('/^CREATE\s+USER/i', $line) === 1))->toBeFalse();
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('prints every statement line in the strict REVOKE / GRANT shape', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);

    $output = Artisan::output();
    $statements = array_values(array_filter(
        array_map('trim', explode("\n", $output)),
        fn ($line) => $line !== '' && ! str_starts_with($line, '--'),
    ));
    $shape = "/\\A(REVOKE ALL PRIVILEGES, GRANT OPTION FROM|SET DEFAULT ROLE NONE TO|REVOKE `[^`]+`@`[^`]+` FROM|GRANT (SELECT|SELECT, INSERT|SELECT, INSERT, UPDATE|SELECT, INSERT, UPDATE, DELETE) ON `[^`]+`\\.`[^`]+` TO) 'app_user'@'10\\.0\\.0\\.%';\\z/";

    expect($statements)->not->toBeEmpty()
        ->and($output)->toContain("-- WARNING: the REVOKE below is account-wide: it removes every privilege of 'app_user'@'10.0.0.%' on ALL databases");

    foreach ($statements as $line) {
        expect($line)->toMatch($shape);
    }
});

it('grants adjustment_requests SELECT, INSERT, UPDATE without DELETE (Phase 8b, "No delete" tier)', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);
    $database = config('database.connections.'.config('database.default').'.database');

    expect(Artisan::output())->toContain("GRANT SELECT, INSERT, UPDATE ON `{$database}`.`adjustment_requests` TO 'app_user'@'10.0.0.%';");
});

it('grants fraud_flags the default SELECT, INSERT, UPDATE, DELETE (Phase 8b)', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);
    $database = config('database.connections.'.config('database.default').'.database');

    expect(Artisan::output())->toContain("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$database}`.`fraud_flags` TO 'app_user'@'10.0.0.%';");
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

it('revokes a MySQL 8 role holding ALL on the database, so ledger_entries stays insert-only', function () {
    $root = grantsRoot();
    $database = config('database.connections.'.config('database.default').'.database');
    $role = $root->quote(GRANTS_ROLE)."@'%'";

    $root->exec("CREATE ROLE {$role}");
    $root->exec("GRANT ALL PRIVILEGES ON `{$database}`.* TO {$role}");
    $root->exec("GRANT {$role} TO ".grantsAccount());
    $root->exec('SET DEFAULT ROLE ALL TO '.grantsAccount());
    expect(grantsDenial('UPDATE ledger_entries SET reason = reason WHERE 1 = 0'))->toBeNull();

    // The default connection runs inside RefreshDatabase's transaction, whose snapshot
    // predates the role grant above; read mysql.role_edges through a fresh connection.
    config(['database.connections.grants_fresh' => config('database.connections.'.config('database.default'))]);
    expect(Artisan::call('db:grants', ['--user' => GRANTS_USER, '--host' => grantsHost(), '--database' => 'grants_fresh']))->toBe(0);
    $script = Artisan::output();
    expect($script)->toContain('REVOKE `'.GRANTS_ROLE."`@`%` FROM '".GRANTS_USER."'@'".grantsHost()."';");
    grantsApplyScript($script);

    $now = now()->format('Y-m-d H:i:s');
    $root->exec("INSERT INTO ledger_entries (group_ulid, wallet_user_id, type, bucket, amount, balance_after, idempotency_key, created_at)
        VALUES ('01JGRANTS00000000000000005', {$this->fixtures['user_id']}, 'cash_in', 'available', 50, 50, 'grants-test:role', '$now')");

    expect(grantsDenial("UPDATE ledger_entries SET reason = 'tampered' WHERE idempotency_key = 'grants-test:role'"))->toBe(['42000', 1142])
        ->and(grantsDenial("DELETE FROM ledger_entries WHERE idempotency_key = 'grants-test:role'"))->toBe(['42000', 1142])
        ->and((int) $root->query('SELECT COUNT(*) FROM mysql.role_edges WHERE TO_USER = '.$root->quote(GRANTS_USER))->fetchColumn())->toBe(0);
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('warns to check roles by hand when mysql.role_edges cannot be read', function () {
    config(['database.connections.grants_restricted' => array_merge(
        config('database.connections.'.config('database.default')),
        ['username' => GRANTS_USER, 'password' => grantsPassword()],
    )]);

    expect(Artisan::call('db:grants', ['--user' => 'app', '--host' => '%', '--database' => 'grants_restricted']))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('-- WARNING: could not read mysql.role_edges')
        ->toContain('keep activate_all_roles_on_login OFF')
        ->toContain("SET DEFAULT ROLE NONE TO 'app'@'%';")
        ->not->toMatch('/^REVOKE `/m');
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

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

it('keeps payout_accounts in the default tier and cash_ins, cash_outs and payment_webhooks without DELETE (Phase 9)', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);
    $database = config('database.connections.'.config('database.default').'.database');
    $output = Artisan::output();

    expect($output)->toContain("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$database}`.`payout_accounts` TO 'app_user'@'10.0.0.%';");

    foreach (['cash_ins', 'cash_outs', 'payment_webhooks', 'wallets'] as $table) {
        expect($output)->toContain("GRANT SELECT, INSERT, UPDATE ON `{$database}`.`{$table}` TO 'app_user'@'10.0.0.%';");
    }
});

// ---------------------------------------------------------------------------
// Phase 10 plan task 3 (Q5): the maintenance account
// ---------------------------------------------------------------------------
//
// `db:grants --role=maintenance` prints, for the maintenance user, the same
// leading REVOKE and role revokes as the app role, then exactly: SELECT, LOCK
// TABLES, SHOW VIEW on the schema (for the dump, which skips triggers), DELETE on
// payment_webhooks and a column grant UPDATE (`payload`) on payment_webhooks.
// --role=app (the default) is unchanged; any other role is refused.

const MAINT_USER = 'bayanihan_maint_grants_test';

function grantsStatements(string $output): array
{
    return array_values(array_filter(
        array_map('trim', explode("\n", $output)),
        fn ($line) => $line !== '' && ! str_starts_with($line, '--'),
    ));
}

function maintPassword(): string
{
    static $password;

    return $password ??= bin2hex(random_bytes(12));
}

function maintAccount(): string
{
    return grantsRoot()->quote(MAINT_USER).'@'.grantsRoot()->quote(grantsHost());
}

function maintApp(): PDO
{
    return grantsConnect(MAINT_USER, maintPassword());
}

/**
 * @return array{string, int}|null
 */
function maintDenial(string $sql): ?array
{
    try {
        maintApp()->exec($sql);
    } catch (PDOException $e) {
        return [(string) $e->errorInfo[0], (int) $e->errorInfo[1]];
    }

    return null;
}

function maintCleanup(): void
{
    $root = grantsRoot();
    $root->exec("DELETE FROM payment_webhooks WHERE event_id LIKE 'invalid:maintgrants%' OR event_id LIKE 'evt_maintgrants%'");
    $root->exec('DROP USER IF EXISTS '.maintAccount());
}

function maintCreate(): void
{
    maintCleanup();
    $root = grantsRoot();
    $root->exec('CREATE USER '.maintAccount().' IDENTIFIED BY '.$root->quote(maintPassword()));
    expect(Artisan::call('db:grants', ['--user' => MAINT_USER, '--host' => grantsHost(), '--role' => 'maintenance']))->toBe(0);
    grantsApplyScript(Artisan::output());
}

function maintWebhook(string $eventId, bool $valid, int $daysAgo, ?string $error = null): int
{
    $root = grantsRoot();
    $at = now()->subDays($daysAgo)->format('Y-m-d H:i:s');
    $root->exec("INSERT INTO payment_webhooks (provider, event_id, event_type, signature_valid, payload, processed_at, error, attempts, created_at)
        VALUES ('fake', ".$root->quote($eventId).", 'checkout.paid', ".($valid ? 1 : 0).", '{\"id\": \"x\"}', '$at', ".($error === null ? 'NULL' : $root->quote($error)).", 1, '$at')");

    return (int) $root->lastInsertId();
}

it('prints exactly the maintenance grants for --role=maintenance', function () {
    expect(Artisan::call('db:grants', ['--user' => 'maint_user', '--host' => '10.0.0.%', '--role' => 'maintenance']))->toBe(0);
    $database = config('database.connections.'.config('database.default').'.database');

    expect(grantsStatements(Artisan::output()))->toBe([
        "REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'maint_user'@'10.0.0.%';",
        "SET DEFAULT ROLE NONE TO 'maint_user'@'10.0.0.%';",
        "GRANT SELECT, LOCK TABLES, SHOW VIEW ON `{$database}`.* TO 'maint_user'@'10.0.0.%';",
        "GRANT DELETE ON `{$database}`.`payment_webhooks` TO 'maint_user'@'10.0.0.%';",
        "GRANT UPDATE (`payload`) ON `{$database}`.`payment_webhooks` TO 'maint_user'@'10.0.0.%';",
    ]);
});

it('prints the same app grants for --role=app as without a role', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);
    $default = Artisan::output();
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%', '--role' => 'app']))->toBe(0);

    expect(Artisan::output())->toBe($default);
});

it('refuses an unknown --role and prints no grant', function (string $role) {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%', '--role' => $role]))->toBe(1)
        ->and(Artisan::output())->not->toContain('GRANT ')->not->toContain('REVOKE');
})->with(['root', 'Maintenance', "maintenance\n", '']);

it('lets the maintenance user delete and stub payment_webhooks and nothing else', function () {
    try {
        maintCreate();
        $invalid = maintWebhook('invalid:maintgrants1', false, 40, 'invalid_signature');
        $applied = maintWebhook('evt_maintgrants2', true, 200);

        expect(maintDenial("UPDATE payment_webhooks SET payload = '{\"pruned\": true}' WHERE id = {$applied}"))->toBeNull()
            ->and(maintDenial("DELETE FROM payment_webhooks WHERE id = {$invalid}"))->toBeNull()
            ->and((int) maintApp()->query('SELECT COUNT(*) FROM ledger_entries')->fetchColumn())->toBeGreaterThanOrEqual(0)
            ->and(maintDenial("UPDATE payment_webhooks SET error = 'tampered' WHERE id = {$applied}"))->toBe(['42000', 1143])
            ->and(maintDenial("INSERT INTO payment_webhooks (provider, event_id, event_type, signature_valid, payload, created_at) VALUES ('fake', 'evt_maintgrants3', 'x', 1, '{}', NOW())")[0] ?? null)->toBe('42000')
            ->and(maintDenial('DELETE FROM ledger_entries WHERE 1 = 0'))->toBe(['42000', 1142])
            ->and(maintDenial('DELETE FROM cash_ins WHERE 1 = 0'))->toBe(['42000', 1142])
            ->and(maintDenial('UPDATE wallets SET version = version WHERE 1 = 0'))->toBe(['42000', 1142])
            ->and(maintDenial('DELETE FROM admin_logs WHERE 1 = 0'))->toBe(['42000', 1142]);

        $root = grantsRoot();
        expect($root->query("SELECT payload FROM payment_webhooks WHERE id = {$applied}")->fetchColumn())->toBe('{"pruned": true}')
            ->and((int) $root->query("SELECT COUNT(*) FROM payment_webhooks WHERE id = {$invalid}")->fetchColumn())->toBe(0)
            ->and(grantsDenial('DELETE FROM payment_webhooks WHERE 1 = 0'))->toBe(['42000', 1142]);
    } finally {
        maintCleanup();
    }
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('prunes for real through a maintenance user created from the printed script', function () {
    try {
        maintCreate();
        (new SettingSeeder)->run();
        Settings::flush();
        $invalid = maintWebhook('invalid:maintgrants4', false, 40, 'invalid_signature');
        $applied = maintWebhook('evt_maintgrants5', true, 200);
        $errored = maintWebhook('evt_maintgrants6', true, 400, 'amount_mismatch');
        config(['database.connections.mysql_maintenance' => array_merge(
            config('database.connections.'.config('database.default')),
            ['username' => MAINT_USER, 'password' => maintPassword()],
        )]);
        DB::purge('mysql_maintenance');

        expect(Artisan::call('webhooks:prune'))->toBe(0);

        $root = grantsRoot();
        expect((int) $root->query("SELECT COUNT(*) FROM payment_webhooks WHERE id = {$invalid}")->fetchColumn())->toBe(0)
            ->and($root->query("SELECT payload FROM payment_webhooks WHERE id = {$applied}")->fetchColumn())->toBe('{"pruned": true}')
            ->and($root->query("SELECT payload FROM payment_webhooks WHERE id = {$errored}")->fetchColumn())->toBe('{"id": "x"}');
    } finally {
        DB::purge('mysql_maintenance');
        maintCleanup();
    }
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('lets the app user insert and select consents', function () {
    $app = grantsApp();
    $now = now()->format('Y-m-d H:i:s');

    $app->exec("INSERT INTO consents (user_id, kind, version, accepted_at) VALUES ({$this->fixtures['user_id']}, 'privacy', '2026-12-01', '$now')");

    expect((int) $app->query("SELECT COUNT(*) FROM consents WHERE user_id = {$this->fixtures['user_id']}")->fetchColumn())->toBe(1);
})->skip(! env('DB_GRANTS_TEST'), 'needs DB_GRANTS_TEST=1');

it('grants SELECT, INSERT only to exactly the tables of the models that use InsertOnly', function () {
    expect(Artisan::call('db:grants', ['--user' => 'app_user', '--host' => '10.0.0.%']))->toBe(0);
    preg_match_all('/^GRANT SELECT, INSERT ON `[^`]+`\\.`([^`]+)` TO/m', Artisan::output(), $matches);

    $insertOnly = [];

    foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');

        if (class_exists($class) && in_array(InsertOnly::class, class_uses_recursive($class), true)) {
            $insertOnly[] = (new $class)->getTable();
        }
    }

    sort($insertOnly);
    $granted = $matches[1];
    sort($granted);

    expect($insertOnly)->toContain('consents', 'ledger_entries', 'admin_logs')
        ->and($granted)->toBe($insertOnly);
});

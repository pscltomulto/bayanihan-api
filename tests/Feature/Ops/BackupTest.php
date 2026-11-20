<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Symfony\Component\Process\ExecutableFinder;

/*
| Phase 10 plan task 4 (Q4, D6): daily off-site database backups with
| spatie/laravel-backup.
|
| Contract:
|   config/backup.php  backup.source.databases ['mysql_maintenance'], no files;
|                      destination disk 'backups'; password BACKUP_ARCHIVE_PASSWORD,
|                      AES-256; notifications by mail only, to BACKUP_NOTIFY_MAIL;
|                      cleanup: all for 7 days, daily for 16, weekly for 8 weeks,
|                      monthly for 6 months, no yearly; the monitor watches 'backups'.
|   mysql_maintenance dumps with --single-transaction (dump.use_single_transaction).
|   routes/console.php registers backup:clean 01:00, backup:run --only-db 01:30 and
|   backup:monitor 09:00 Manila only when config('bayanihan.ops.backups.enabled') is
|   true when the file is loaded; the run and the clean on one server.
|   backup:run with backups disabled exits non-zero with "backups are not configured".
| These tests run the real mysqldump against the test database: it must be on
| PATH (or set as the maintenance connection's dump.dump_binary_path).
*/

const BACKUP_TEST_PASSWORD = 'archive-pass-for-tests-only';

beforeEach(function () {
    Storage::fake('backups');
    Notification::fake();
});

function backupsOn(): void
{
    expect(class_exists('Spatie\Backup\BackupServiceProvider'))->toBeTrue('spatie/laravel-backup is not installed')
        ->and(config('database.connections.mysql_maintenance'))->toBeArray('The mysql_maintenance connection is not configured');

    $binary = config('database.connections.mysql_maintenance.dump.dump_binary_path');
    expect($binary !== null && $binary !== '' ? is_executable(rtrim((string) $binary, '/').'/mysqldump') : (new ExecutableFinder)->find('mysqldump') !== null)
        ->toBeTrue('mysqldump must be on PATH (or the maintenance connection\'s dump.dump_binary_path) for the backup tests');

    $app = config('database.connections.'.config('database.default'));
    config([
        'bayanihan.ops.backups.enabled' => true,
        'backup.backup.password' => BACKUP_TEST_PASSWORD,
        'backup.notifications.mail.to' => 'ops@bayanihan.test',
        'database.connections.mysql_maintenance.username' => $app['username'],
        'database.connections.mysql_maintenance.password' => $app['password'],
    ]);
    DB::purge('mysql_maintenance');
}

/**
 * @return list<string>
 */
function backupArchives(): array
{
    return array_values(array_filter(Storage::disk('backups')->allFiles(), fn (string $path) => str_ends_with($path, '.zip')));
}

/**
 * @return list<Event>
 */
function scheduleWithBackups(bool $enabled): array
{
    config(['bayanihan.ops.backups.enabled' => $enabled]);
    $schedule = new Schedule(config('app.timezone'));
    app()->instance(Schedule::class, $schedule);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    return $schedule->events();
}

function backupEvent(array $events, string $command): ?Event
{
    return collect($events)->first(fn (Event $event) => str_contains((string) $event->command, $command));
}

/**
 * @param  array<string, string>  $env
 * @return array<string, mixed>
 */
function backupConfigWith(array $env): array
{
    $saved = [];

    foreach ($env as $key => $value) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    try {
        expect(is_file(config_path('backup.php')))->toBeTrue('config/backup.php is missing');

        return require config_path('backup.php');
    } finally {
        foreach ($saved as $key => [$env, $server]) {
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }

            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }

            putenv($key);
        }
    }
}

it('writes one AES-256 encrypted archive whose dump needs the password and holds the schema', function () {
    backupsOn();

    $exit = Artisan::call('backup:run', ['--only-db' => true, '--disable-notifications' => true]);
    expect($exit)->toBe(0, Artisan::output());

    $archives = backupArchives();
    expect($archives)->toHaveCount(1);
    $local = storage_path('framework/testing/backup-check-'.getmypid().'.zip');
    file_put_contents($local, Storage::disk('backups')->get($archives[0]));

    try {
        $zip = new ZipArchive;
        expect($zip->open($local))->toBeTrue();
        $dumps = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            expect($stat['encryption_method'])->toBe(ZipArchive::EM_AES_256, "{$stat['name']} is not AES-256 encrypted");

            if (preg_match('/\.sql(\.gz)?$/', $stat['name']) === 1) {
                $dumps[] = $i;
            }
        }

        expect($dumps)->toHaveCount(1)
            ->and($zip->getFromIndex($dumps[0]))->toBeFalse();
        $zip->setPassword(BACKUP_TEST_PASSWORD);
        $sql = (string) $zip->getFromIndex($dumps[0]);
        $sql = str_ends_with((string) $zip->getNameIndex($dumps[0]), '.gz') ? (string) gzdecode($sql) : $sql;
        $zip->close();

        expect($sql)->toContain('CREATE TABLE `ledger_entries`')
            ->toContain('CREATE TABLE `payment_webhooks`');
    } finally {
        @unlink($local);
    }
});

it('dumps the maintenance connection only, with no files', function () {
    expect(config('backup.backup.source.databases'))->toBe(['mysql_maintenance'])
        ->and(config('backup.backup.source.files.include'))->toBe([])
        ->and(config('backup.backup.destination.disks'))->toBe(['backups'])
        ->and(config('database.connections.mysql_maintenance.dump.use_single_transaction'))->toBeTrue();
});

it('fails, writes no archive and mails the failure when the maintenance account is refused', function () {
    backupsOn();
    config(['database.connections.mysql_maintenance.password' => 'wrong-password-'.bin2hex(random_bytes(4))]);
    DB::purge('mysql_maintenance');

    expect(Artisan::call('backup:run', ['--only-db' => true]))->not->toBe(0)
        ->and(backupArchives())->toBe([]);

    Notification::assertSentTimes('Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification', 1);
});

it('sends every backup notification by mail only, to BACKUP_NOTIFY_MAIL', function () {
    $config = backupConfigWith(['BACKUP_NOTIFY_MAIL' => 'ops@bayanihan.test', 'BACKUP_ARCHIVE_PASSWORD' => 'from-env']);

    expect($config['notifications']['mail']['to'])->toBe('ops@bayanihan.test')
        ->and($config['backup']['password'])->toBe('from-env')
        ->and($config['notifications']['notifications'])->not->toBeEmpty();

    foreach ($config['notifications']['notifications'] as $notification => $channels) {
        expect($channels)->toBe(['mail'], $notification);
    }
});

it('keeps all backups for 7 days, then daily for 16 days, weekly for 8 weeks and monthly for 6 months', function () {
    expect(config('backup.cleanup.default_strategy'))->toMatchArray([
        'keep_all_backups_for_days' => 7,
        'keep_daily_backups_for_days' => 16,
        'keep_weekly_backups_for_weeks' => 8,
        'keep_monthly_backups_for_months' => 6,
        'keep_yearly_backups_for_years' => 0,
    ])
        ->and(collect(config('backup.monitor_backups'))->pluck('disks')->flatten()->all())->toBe(['backups']);
});

it('dumps through the maintenance account without tablespaces or triggers, which it has no grant for', function () {
    config(['database.connections.mysql_maintenance.username' => 'bayanihan_maint']);

    $command = DbDumperFactory::createFromConnection('mysql_maintenance')->getDumpCommand('dump.sql', 'credentials.cnf');

    expect($command)->toContain('--no-tablespaces')->toContain('--skip-triggers');
});

it('refuses backup:run with a clear message when backups are not configured', function () {
    config(['bayanihan.ops.backups.enabled' => false]);

    expect(Artisan::call('backup:run', ['--only-db' => true]))->not->toBe(0)
        ->and(strtolower(Artisan::output()))->toContain('backups are not configured')
        ->and(Storage::disk('backups')->allFiles())->toBe([]);
});

it('reads an empty BACKUP_ARCHIVE_PASSWORD as no password', function () {
    expect(data_get(backupConfigWith(['BACKUP_ARCHIVE_PASSWORD' => '']), 'backup.password'))->toBeNull()
        ->and(data_get(backupConfigWith(['BACKUP_ARCHIVE_PASSWORD' => BACKUP_TEST_PASSWORD]), 'backup.password'))->toBe(BACKUP_TEST_PASSWORD);
});

it('refuses backup:run in any environment without :dataset', function (array $config, string $message) {
    backupsOn();
    config($config);

    expect(Artisan::call('backup:run', ['--only-db' => true, '--disable-notifications' => true]))->not->toBe(0)
        ->and(Artisan::output())->toContain($message)
        ->and(Storage::disk('backups')->allFiles())->toBe([]);
})->with([
    'a maintenance user' => [['database.connections.mysql_maintenance.username' => ''], 'DB_MAINT_USERNAME'],
    'an archive password' => [['backup.backup.password' => ''], 'BACKUP_ARCHIVE_PASSWORD'],
    'an archive password (null)' => [['backup.backup.password' => null], 'BACKUP_ARCHIVE_PASSWORD'],
]);

it('schedules no backup command when backups are disabled', function () {
    $events = scheduleWithBackups(false);

    expect(collect($events)->filter(fn (Event $event) => str_contains((string) $event->command, 'backup:'))->all())->toBe([]);
});

it('schedules the clean at 01:00, the database backup at 01:30 and the monitor at 09:00 Manila when enabled', function () {
    $events = scheduleWithBackups(true);
    $times = [];

    foreach (['backup:clean' => '01:00', 'backup:run' => '01:30', 'backup:monitor' => '09:00'] as $command => $time) {
        $event = backupEvent($events, $command);
        expect($event)->not->toBeNull("{$command} is not scheduled");
        $times[$command] = $event->nextRunDate()->setTimezone('Asia/Manila')->format('H:i');
        expect($event->nextRunDate(now()->addDay())->diffInHours($event->nextRunDate(now()->addDays(2))))->toEqual(24.0);
    }

    expect($times)->toBe(['backup:clean' => '01:00', 'backup:run' => '01:30', 'backup:monitor' => '09:00'])
        ->and((string) backupEvent($events, 'backup:run')->command)->toContain('--only-db')
        ->and(backupEvent($events, 'backup:run')->onOneServer)->toBeTrue()
        ->and(backupEvent($events, 'backup:clean')->onOneServer)->toBeTrue();
});

it('documents the backup runbook and the restore drill in docs/ops.md', function () {
    $file = base_path('docs/ops.md');
    expect(is_file($file))->toBeTrue('docs/ops.md is missing');

    expect((string) file_get_contents($file))
        ->toContain('7zz x -p"$BACKUP_ARCHIVE_PASSWORD"')
        ->not->toContain('unzip -P')
        ->toContain('restore/db-dumps/mysql-<DB_DATABASE>.sql')
        ->toContain('php artisan ledger:check')
        ->toMatch('/versioning/i')
        ->toMatch('/object lock/i')
        ->toMatch('/write-only/i');
});

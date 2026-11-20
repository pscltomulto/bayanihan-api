<?php

/*
| Phase 10 plan task 1: the ops config and its env placeholders.
|
| Contract:
|   config/bayanihan.php  ops.backups.enabled  true only when BACKUP_DISK_BUCKET is set
|                         ops.maintenance_connection  'mysql_maintenance'
|   config/database.php   connections.mysql_maintenance: the app's host, port and
|                         database with DB_MAINT_USERNAME / DB_MAINT_PASSWORD, never
|                         falling back to the app's own account
|   config/filesystems.php disks.backups: s3 driver on its own BACKUP_DISK_* keys, throw on
|                         failure
| Every new key sits in .env.example and .env.production.example with an empty
| value (SENTRY_TRACES_SAMPLE_RATE is 0: errors only, Q7).
*/

const OPS_ENV_KEYS = [
    'SENTRY_LARAVEL_DSN' => '', 'SENTRY_TRACES_SAMPLE_RATE' => '0', 'SENTRY_RELEASE' => '', 'PULSE_ENABLED' => '',
    'DB_MAINT_USERNAME' => '', 'DB_MAINT_PASSWORD' => '',
    'BACKUP_DISK_KEY' => '', 'BACKUP_DISK_SECRET' => '', 'BACKUP_DISK_BUCKET' => '', 'BACKUP_DISK_REGION' => '', 'BACKUP_DISK_ENDPOINT' => '',
    'BACKUP_ARCHIVE_PASSWORD' => '', 'BACKUP_NOTIFY_MAIL' => '',
];

/**
 * Load a config file as it reads with the given environment (null unsets a key), then restore the environment.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function opsConfigWith(string $file, array $env): array
{
    $saved = [];

    foreach ($env as $key => $value) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            continue;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    try {
        return require config_path($file);
    } finally {
        foreach ($saved as $key => [$env, $server, $put]) {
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

            putenv($put === false ? $key : "{$key}={$put}");
        }
    }
}

/**
 * @return array<string, string> KEY => value as written in the env file
 */
function opsEnvFile(string $name): array
{
    $values = [];

    foreach (file(base_path($name), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $m) === 1) {
            $values[$m[1]] = trim($m[2], '"');
        }
    }

    return $values;
}

it('lists every new ops key in :dataset with an empty placeholder', function (string $file) {
    $values = opsEnvFile($file);

    foreach (OPS_ENV_KEYS as $key => $expected) {
        expect($values)->toHaveKey($key, message: "{$key} is missing from {$file}")
            ->and($values[$key])->toBe($expected, "{$key} in {$file}");
    }
})->with(['.env.example', '.env.production.example']);

it('turns backups on only when the backup bucket and the maintenance user are set', function (string $bucket, string $user, bool $enabled) {
    expect(data_get(opsConfigWith('bayanihan.php', ['BACKUP_DISK_BUCKET' => $bucket, 'DB_MAINT_USERNAME' => $user]), 'ops.backups.enabled'))->toBe($enabled);
})->with([
    'neither' => ['', '', false],
    'bucket only' => ['bayanihan-backups-test', '', false],
    'maintenance user only' => ['', 'bayanihan_maint', false],
    'both' => ['bayanihan-backups-test', 'bayanihan_maint', true],
]);

it('records Pulse unless PULSE_ENABLED is false', function (?string $value, bool $enabled) {
    expect(opsConfigWith('pulse.php', ['PULSE_ENABLED' => $value])['enabled'])->toBe($enabled);
})->with([
    'missing' => [null, true],
    'empty' => ['', true],
    'true' => ['true', true],
    'false' => ['false', false],
    '0' => ['0', false],
]);

it('names the maintenance connection in the ops config', function () {
    expect(config('bayanihan.ops.maintenance_connection'))->toBe('mysql_maintenance')
        ->and(config('bayanihan.ops.backups.enabled'))->toBeFalse();
});

it('points the maintenance connection at the app database with its own account', function () {
    $connections = opsConfigWith('database.php', ['DB_MAINT_USERNAME' => 'bayanihan_maint', 'DB_MAINT_PASSWORD' => 'maint-secret'])['connections'];

    expect($connections)->toHaveKey('mysql_maintenance');
    $maintenance = $connections['mysql_maintenance'];
    expect($maintenance['driver'])->toBe('mysql')
        ->and($maintenance['host'])->toBe($connections['mysql']['host'])
        ->and($maintenance['port'])->toBe($connections['mysql']['port'])
        ->and($maintenance['database'])->toBe($connections['mysql']['database'])
        ->and($maintenance['username'])->toBe('bayanihan_maint')
        ->and($maintenance['password'])->toBe('maint-secret');
});

it('never falls back to the app account when DB_MAINT_USERNAME is empty', function () {
    $connections = opsConfigWith('database.php', ['DB_MAINT_USERNAME' => '', 'DB_MAINT_PASSWORD' => '', 'DB_USERNAME' => 'bayanihan_app', 'DB_PASSWORD' => 'app-secret'])['connections'];

    expect($connections['mysql_maintenance']['username'] ?? null)->toBeEmpty()
        ->and($connections['mysql_maintenance']['password'] ?? null)->not->toBe('app-secret');
});

it('reads the maintenance connection URL from DB_MAINT_URL only, never DB_URL', function () {
    $withUrl = opsConfigWith('database.php', ['DB_MAINT_URL' => 'mysql://bayanihan_maint:maint-secret@db.internal:3306/bayanihan', 'DB_URL' => 'mysql://bayanihan_app:app-secret@db.internal/bayanihan']);
    $withoutUrl = opsConfigWith('database.php', ['DB_MAINT_URL' => null, 'DB_URL' => 'mysql://bayanihan_app:app-secret@db.internal/bayanihan']);

    expect($withUrl['connections']['mysql_maintenance']['url'] ?? null)->toBe('mysql://bayanihan_maint:maint-secret@db.internal:3306/bayanihan')
        ->and($withoutUrl['connections']['mysql_maintenance'])->toHaveKey('url')
        ->and($withoutUrl['connections']['mysql_maintenance']['url'])->toBeNull();
});

it('defines the backups disk on its own S3-compatible keys, throwing on failure', function () {
    $disk = opsConfigWith('filesystems.php', [
        'BACKUP_DISK_KEY' => 'backup-key', 'BACKUP_DISK_SECRET' => 'backup-secret', 'BACKUP_DISK_BUCKET' => 'bayanihan-backups-test',
        'BACKUP_DISK_REGION' => 'ap-southeast-1', 'BACKUP_DISK_ENDPOINT' => 'https://s3.backup.example.test',
    ])['disks']['backups'] ?? null;

    expect($disk)->toBeArray()
        ->and($disk['driver'])->toBe('s3')
        ->and($disk['key'])->toBe('backup-key')
        ->and($disk['secret'])->toBe('backup-secret')
        ->and($disk['bucket'])->toBe('bayanihan-backups-test')
        ->and($disk['region'])->toBe('ap-southeast-1')
        ->and($disk['endpoint'])->toBe('https://s3.backup.example.test')
        ->and($disk['throw'])->toBeTrue();
});

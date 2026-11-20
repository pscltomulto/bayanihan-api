<?php

namespace App\Console\Commands;

use Spatie\Backup\Commands\BackupCommand;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Notifications\EventHandler;

/**
 * The package's backup:run, refused while no off-site bucket is configured so
 * a manual run can't write the dump anywhere else, and without the maintenance
 * account or the archive password in every environment (decision 0010, Q4).
 */
class BackupRunCommand extends BackupCommand
{
    public function handle(): int
    {
        if (! config('bayanihan.ops.backups.enabled')) {
            $this->error('Backups are not configured: set BACKUP_DISK_BUCKET, the other BACKUP_DISK_* keys and DB_MAINT_USERNAME.');

            return self::FAILURE;
        }

        $refusals = [
            'DB_MAINT_USERNAME' => (string) config('database.connections.'.config('bayanihan.ops.maintenance_connection').'.username'),
            'BACKUP_ARCHIVE_PASSWORD' => (string) config('backup.backup.password'),
        ];

        foreach ($refusals as $key => $value) {
            if ($value === '') {
                $this->error("Backups refused: {$key} is empty.");

                return self::FAILURE;
            }
        }

        // The package resolves its config when the command is built and turns
        // notifications off for the whole process on --disable-notifications;
        // each run reads the current config and decides for itself.
        app()->forgetInstance(Config::class);
        $this->config = app(Config::class);
        EventHandler::enable();

        return parent::handle();
    }
}

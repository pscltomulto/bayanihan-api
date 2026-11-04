<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Deletes notifications older than KEEP_DAYS. The ids are a plain read and the
 * delete goes by primary key, so it never range-locks the index the inserts use.
 */
class PruneNotifications implements ShouldQueue
{
    use Queueable;

    public const KEEP_DAYS = 90;

    public const BATCH = 1000;

    public function handle(): void
    {
        $before = now()->subDays(self::KEEP_DAYS);

        do {
            $ids = DB::table('notifications')->where('created_at', '<', $before)->limit(self::BATCH)->pluck('id')->all();

            if ($ids !== []) {
                DB::table('notifications')->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::BATCH);
    }
}

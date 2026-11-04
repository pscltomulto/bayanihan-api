<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class PruneNotifications implements ShouldQueue
{
    use Queueable;

    public const KEEP_DAYS = 90;

    public const BATCH = 1000;

    public function handle(): void
    {
        $before = now()->subDays(self::KEEP_DAYS);

        do {
            $deleted = DB::table('notifications')->where('created_at', '<', $before)->limit(self::BATCH)->delete();
        } while ($deleted === self::BATCH);
    }
}

<?php

namespace App\Jobs;

use App\Enums\CashInStatus;
use App\Models\CashIn;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Expires unpaid checkouts 10 minutes past expires_at. The grace leaves room
 * for a paid webhook that is still on its way; a paid event after expiry is
 * still credited (0009 D8). One conditional UPDATE, so a rerun is a no-op.
 */
class ExpireCashIns implements ShouldQueue
{
    use Queueable;

    public const GRACE_MINUTES = 10;

    public function handle(): void
    {
        CashIn::query()
            ->where('status', CashInStatus::Pending)
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->update(['status' => CashInStatus::Expired, 'failure_reason' => 'expired']);
    }
}

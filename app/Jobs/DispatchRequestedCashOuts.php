<?php

namespace App\Jobs;

use App\Enums\CashOutStatus;
use App\Models\CashOut;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queues the payout of every cash-out still requested MIN_AGE_MINUTES after
 * it was made, for when its own job was never queued (the dispatch failed
 * after the commit, or the process died between them). ProcessCashOut is
 * unique per cash-out, so one already queued is not queued again.
 */
class DispatchRequestedCashOuts implements ShouldQueue
{
    use Queueable;

    public const MIN_AGE_MINUTES = 5;

    private const BATCH = 200;

    public function handle(): void
    {
        CashOut::query()
            ->where('status', CashOutStatus::Requested)
            ->where('created_at', '<', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->orderBy('created_at')
            ->limit(self::BATCH)
            ->get()
            ->each(function (CashOut $cashOut): void {
                try {
                    ProcessCashOut::dispatch($cashOut);
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }
}

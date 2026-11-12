<?php

namespace App\Jobs;

use App\Enums\CashOutStatus;
use App\Models\CashOut;
use App\Services\CashOutService;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Refunds payouts that failed definitely and that nobody retried or refunded
 * within timers.failed_payout_refund_hours (0009 Q8). An unknown outcome stays
 * processing, so it is never picked up here.
 */
class RefundFailedPayouts implements ShouldQueue
{
    use Queueable;

    private const BATCH = 200;

    public function handle(CashOutService $cashOuts): void
    {
        $cutoff = now()->subHours((int) Settings::get('timers.failed_payout_refund_hours'));

        CashOut::query()
            ->where('status', CashOutStatus::Failed)
            ->where('failed_at', '<=', $cutoff)
            ->orderBy('failed_at')
            ->limit(self::BATCH)
            ->get()
            ->each(function (CashOut $cashOut) use ($cashOuts, $cutoff): void {
                try {
                    $cashOuts->refundFailed($cashOut, $cutoff);
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }
}

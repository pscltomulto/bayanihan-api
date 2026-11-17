<?php

namespace App\Jobs;

use App\Services\Admin\FraudService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The daily fraud scan (decision 0008, Q19; decision 0009 Q7, Q14): raises the
 * pair-trading, fast cash-out and adjustment-split flags staff review on
 * /admin/fraud-flags. Writes no admin log, moves no money and changes no
 * cash-out.
 */
class DetectFraud implements ShouldQueue
{
    use Queueable;

    public function handle(FraudService $fraud): void
    {
        $fraud->detectPairTrading();
        $fraud->detectFastCashOuts();
        $fraud->detectAdjustmentSplits();
    }
}

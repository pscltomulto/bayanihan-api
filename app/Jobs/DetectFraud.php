<?php

namespace App\Jobs;

use App\Services\Admin\FraudService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The daily fraud scan (decision 0008, Q19): raises the pair-trading flags
 * staff review on /admin/fraud-flags. Writes no admin log and moves no money.
 */
class DetectFraud implements ShouldQueue
{
    use Queueable;

    public function handle(FraudService $fraud): void
    {
        $fraud->detectPairTrading();
    }
}

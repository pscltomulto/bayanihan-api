<?php

namespace App\Jobs;

use App\Models\CashOut;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessCashOut implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly CashOut $cashOut) {}

    public function handle(): void
    {
        // Sending the payout is plan task 9 (claim, sendPayout, result); a request waits as requested until then.
    }
}

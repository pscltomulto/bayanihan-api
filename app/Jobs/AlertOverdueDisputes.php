<?php

namespace App\Jobs;

use App\Services\DisputeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The hourly dispute SLA alert (decision 0008, Q20): mails owners and admins
 * once per dispute past its decision due time. Decides nothing.
 */
class AlertOverdueDisputes implements ShouldQueue
{
    use Queueable;

    public function handle(DisputeService $disputes): void
    {
        $disputes->alertOverdue();
    }
}

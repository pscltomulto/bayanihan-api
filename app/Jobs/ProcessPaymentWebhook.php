<?php

namespace App\Jobs;

use App\Models\PaymentWebhook;
use App\Services\PaymentWebhookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessPaymentWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly PaymentWebhook $webhook)
    {
        $this->afterCommit();
    }

    public function handle(PaymentWebhookService $webhooks): void
    {
        $webhooks->process($this->webhook);
    }
}

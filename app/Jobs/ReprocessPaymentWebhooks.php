<?php

namespace App\Jobs;

use App\Models\PaymentWebhook;
use App\Services\PaymentWebhookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Retries verified events whose queued job did not finish. Events younger
 * than MIN_AGE_MINUTES are left to that job.
 */
class ReprocessPaymentWebhooks implements ShouldQueue
{
    use Queueable;

    public const MIN_AGE_MINUTES = 2;

    public const MAX_ATTEMPTS = 10;

    private const BATCH = 200;

    public function handle(PaymentWebhookService $webhooks): void
    {
        PaymentWebhook::query()
            ->whereNull('processed_at')
            ->where('created_at', '<', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->where('signature_valid', true)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('event_id', 'not like', 'invalid:%')
            ->orderBy('created_at')
            ->limit(self::BATCH)
            ->get()
            ->each(function (PaymentWebhook $webhook) use ($webhooks): void {
                try {
                    $webhooks->process($webhook);
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }
}

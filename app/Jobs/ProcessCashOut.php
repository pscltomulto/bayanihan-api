<?php

namespace App\Jobs;

use App\Enums\CashOutStatus;
use App\Exceptions\PayoutStuck;
use App\Models\CashOut;
use App\Payments\PaymentGatewayManager;
use App\Services\CashOutService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use Throwable;

/**
 * Sends one cash-out's payout: claim under the locks, call the provider with
 * no transaction open, record the result. An unknown outcome (or an exception
 * from the provider call) is retried with the same key and, once the tries
 * run out, stays processing for staff; it is never refunded automatically.
 */
class ProcessCashOut implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Above PaymentGateway::HTTP_TIMEOUT_SECONDS and below every queue
     * connection's retry_after (90), so a job is never redelivered while it
     * still runs; a claim younger than this may still be in flight.
     */
    public const TIMEOUT_SECONDS = 45;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public int $uniqueFor = 3 * 3600;

    public function __construct(public readonly CashOut $cashOut)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->cashOut->id;
    }

    public function handle(CashOutService $cashOuts, PaymentGatewayManager $gateways): void
    {
        try {
            $gateway = $gateways->for($this->cashOut->provider);
        } catch (LogicException $e) {
            $cashOut = $cashOuts->holdUnsendable($this->cashOut);

            if (($cashOut->status === CashOutStatus::Held && $cashOut->held_reason === CashOutService::HELD_PROVIDER_UNAVAILABLE)
                || ($cashOut->status === CashOutStatus::Processing && $cashOut->outcome_unknown)) {
                report(new PayoutStuck($cashOut, $e));
            }

            return;
        }

        $cashOut = $cashOuts->claim($this->cashOut);

        if ($cashOut === null) {
            return;
        }

        try {
            $result = $gateway->sendPayout($cashOut, $cashOuts->payoutKey($cashOut));
        } catch (Throwable $e) {
            $cashOuts->markOutcomeUnknown($cashOut);

            throw $e;
        }

        $cashOuts->recordResult($cashOut, $result);

        if ($result->status === 'unknown') {
            $this->release($this->backoff[min($this->attempts(), count($this->backoff)) - 1]);
        }
    }

    /**
     * Tries ran out or the job failed for good. A claimed cash-out stays
     * processing with an unknown outcome and is marked gave_up_at for
     * CashOut::stuckPayouts(); one never claimed stays requested for
     * DispatchRequestedCashOuts.
     */
    public function failed(?Throwable $e): void
    {
        CashOut::query()->whereKey($this->cashOut->id)->where('status', CashOutStatus::Processing)->update(['gave_up_at' => now()]);

        report(new PayoutStuck($this->cashOut->fresh() ?? $this->cashOut, $e));
    }
}

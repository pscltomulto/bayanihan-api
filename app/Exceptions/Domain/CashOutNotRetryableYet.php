<?php

namespace App\Exceptions\Domain;

/**
 * A staff retry of a payout that failed less than
 * PayoutAdminService::FAILURE_WAIT_MINUTES ago: the provider may still send
 * its late paid event, and a retry then would pay twice.
 */
class CashOutNotRetryableYet extends DomainException
{
    public function __construct(public readonly string $availableAt, string $message = 'This payout failed only a moment ago. It can be retried a little later.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CASH_OUT_NOT_RETRYABLE_YET';
    }

    public function errors(): array
    {
        return ['available_at' => $this->availableAt];
    }
}

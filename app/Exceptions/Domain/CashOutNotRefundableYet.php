<?php

namespace App\Exceptions\Domain;

/**
 * A payout that failed less than PayoutAdminService::REFUND_AFTER_MINUTES ago:
 * the provider may still send its late paid event.
 */
class CashOutNotRefundableYet extends DomainException
{
    public function __construct(public readonly string $availableAt, string $message = 'This payout failed only a moment ago. It can be refunded a little later.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CASH_OUT_NOT_REFUNDABLE_YET';
    }

    public function errors(): array
    {
        return ['available_at' => $this->availableAt];
    }
}

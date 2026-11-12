<?php

namespace App\Exceptions\Domain;

/**
 * bayanihan.payments_live is off. Only new cash-ins and cash-outs are refused;
 * reads, payout accounts and webhooks keep working so in-flight money finishes
 * (decision 0009, Q3).
 */
class PaymentsNotLive extends DomainException
{
    public function __construct(string $message = 'Cash-ins and cash-outs are not available yet.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'PAYMENTS_NOT_LIVE';
    }

    public function status(): int
    {
        return 503;
    }
}

<?php

namespace App\Exceptions\Domain;

/**
 * The wallet's cash_out_frozen flag is set (the platform wallet always is).
 */
class CashOutFrozen extends DomainException
{
    public function __construct(string $message = 'Cash-out is frozen for this wallet.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CASH_OUT_FROZEN';
    }
}

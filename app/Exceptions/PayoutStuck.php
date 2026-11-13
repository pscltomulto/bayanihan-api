<?php

namespace App\Exceptions;

use App\Models\CashOut;
use RuntimeException;
use Throwable;

/**
 * Reported when the payout job gives up on a cash-out: staff must look at it
 * (CashOut::stuckPayouts()).
 */
class PayoutStuck extends RuntimeException
{
    public function __construct(CashOut $cashOut, ?Throwable $previous = null)
    {
        parent::__construct("The payout job gave up on cash-out {$cashOut->ulid} ({$cashOut->status->value}); it is never refunded automatically and needs staff.", 0, $previous);
    }
}

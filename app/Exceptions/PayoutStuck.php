<?php

namespace App\Exceptions;

use App\Enums\CashOutStatus;
use App\Models\CashOut;
use RuntimeException;
use Throwable;

/**
 * Reported when a cash-out's payout cannot go on without staff
 * (CashOut::stuckPayouts() lists the processing ones).
 */
class PayoutStuck extends RuntimeException
{
    public function __construct(CashOut $cashOut, ?Throwable $previous = null)
    {
        $message = match ($cashOut->status) {
            CashOutStatus::Processing => "The payout job gave up on cash-out {$cashOut->ulid}: it is processing with an unknown outcome and may have been paid, so it is never refunded automatically; staff resend it with the same key.",
            CashOutStatus::Requested => "The payout job gave up on cash-out {$cashOut->ulid} before sending it: it is still requested and DispatchRequestedCashOuts queues it again.",
            CashOutStatus::Held => "The payout of cash-out {$cashOut->ulid} was not sent: it is held ({$cashOut->held_reason}) for staff.",
            default => "The payout job gave up on cash-out {$cashOut->ulid} ({$cashOut->status->value}).",
        };

        parent::__construct($message, 0, $previous);
    }
}

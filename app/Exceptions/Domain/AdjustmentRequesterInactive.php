<?php

namespace App\Exceptions\Domain;

class AdjustmentRequesterInactive extends DomainException
{
    public function __construct(string $message = 'The staff member who asked for this adjustment can no longer request adjustments. Reject it, and ask for a new one if it is still needed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ADJUSTMENT_REQUESTER_INACTIVE';
    }
}

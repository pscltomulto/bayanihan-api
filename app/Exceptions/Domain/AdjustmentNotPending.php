<?php

namespace App\Exceptions\Domain;

class AdjustmentNotPending extends DomainException
{
    public function __construct(string $message = 'This adjustment request was already decided.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ADJUSTMENT_NOT_PENDING';
    }
}

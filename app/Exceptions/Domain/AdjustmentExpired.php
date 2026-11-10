<?php

namespace App\Exceptions\Domain;

class AdjustmentExpired extends DomainException
{
    public function __construct(string $message = 'This adjustment request has expired. Ask for a new one.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ADJUSTMENT_EXPIRED';
    }
}

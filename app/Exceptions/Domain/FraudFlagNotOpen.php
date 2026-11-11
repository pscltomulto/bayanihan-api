<?php

namespace App\Exceptions\Domain;

class FraudFlagNotOpen extends DomainException
{
    public function __construct(string $message = 'This fraud flag was already reviewed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'FRAUD_FLAG_NOT_OPEN';
    }
}

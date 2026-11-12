<?php

namespace App\Exceptions\Domain;

class CashOutNotRetryable extends DomainException
{
    public function __construct(string $message = 'This cash-out cannot be retried.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CASH_OUT_NOT_RETRYABLE';
    }

    public function status(): int
    {
        return 409;
    }
}

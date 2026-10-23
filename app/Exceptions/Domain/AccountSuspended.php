<?php

namespace App\Exceptions\Domain;

/**
 * A suspended account tried to change data; it is read-only (decision 0003 #2).
 */
class AccountSuspended extends DomainException
{
    public function __construct(string $message = 'This account is suspended.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ACCOUNT_SUSPENDED';
    }

    public function status(): int
    {
        return 403;
    }
}

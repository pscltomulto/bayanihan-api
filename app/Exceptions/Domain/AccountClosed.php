<?php

namespace App\Exceptions\Domain;

/**
 * The account is closed (or is the platform account) and cannot sign in.
 */
class AccountClosed extends DomainException
{
    public function __construct(string $message = 'This account is closed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ACCOUNT_CLOSED';
    }

    public function status(): int
    {
        return 403;
    }
}

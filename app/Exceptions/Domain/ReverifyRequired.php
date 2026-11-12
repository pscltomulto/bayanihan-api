<?php

namespace App\Exceptions\Domain;

/**
 * The 90-day idle rule (decision 0003 #4): a new ID check must be approved
 * before the next cash-out.
 */
class ReverifyRequired extends DomainException
{
    public function __construct(string $message = 'Please verify your ID again before cashing out.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'REVERIFY_REQUIRED';
    }

    public function status(): int
    {
        return 403;
    }
}

<?php

namespace App\Exceptions\Domain;

/**
 * The idempotency key was already used with a different operation, wallets or amounts.
 */
class IdempotencyConflict extends DomainException
{
    public function __construct(string $message = 'This idempotency key was already used for a different operation.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'IDEMPOTENCY_CONFLICT';
    }
}

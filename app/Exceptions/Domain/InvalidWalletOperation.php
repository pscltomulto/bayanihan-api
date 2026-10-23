<?php

namespace App\Exceptions\Domain;

/**
 * The arguments do not describe a valid money event (for example a split share outside 0..points).
 */
class InvalidWalletOperation extends DomainException
{
    public function __construct(string $message = 'This wallet operation is not valid.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INVALID_WALLET_OPERATION';
    }
}

<?php

namespace App\Exceptions\Domain;

/**
 * The user is already ID verified (tier 2 or an approved verification).
 */
class AlreadyVerified extends DomainException
{
    public function __construct(string $message = 'Your ID is already verified.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ALREADY_VERIFIED';
    }
}

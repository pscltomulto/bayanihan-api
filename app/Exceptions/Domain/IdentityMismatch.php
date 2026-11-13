<?php

namespace App\Exceptions\Domain;

/**
 * A re-verification whose legal name or birth date differs from the ones
 * approved before (owner decision O5: a recycled number must not take over
 * the account's points).
 */
class IdentityMismatch extends DomainException
{
    public function __construct(string $message = 'The name or birth date does not match the ID approved before for this account.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'IDENTITY_MISMATCH';
    }
}

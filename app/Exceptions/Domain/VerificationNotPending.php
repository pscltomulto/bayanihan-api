<?php

namespace App\Exceptions\Domain;

/**
 * The verification was already reviewed, so it cannot be approved or rejected again.
 */
class VerificationNotPending extends DomainException
{
    public function __construct(string $message = 'This ID check was already reviewed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'VERIFICATION_NOT_PENDING';
    }
}

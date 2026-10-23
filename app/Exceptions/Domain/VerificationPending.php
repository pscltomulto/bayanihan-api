<?php

namespace App\Exceptions\Domain;

/**
 * An ID verification is already waiting for review.
 */
class VerificationPending extends DomainException
{
    public function __construct(string $message = 'Your ID is already waiting for review.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'VERIFICATION_PENDING';
    }
}

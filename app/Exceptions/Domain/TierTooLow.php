<?php

namespace App\Exceptions\Domain;

/**
 * The user's verification tier does not allow this action.
 */
class TierTooLow extends DomainException
{
    public function __construct(string $message = 'Your account tier does not allow this yet.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'TIER_TOO_LOW';
    }

    public function status(): int
    {
        return 403;
    }
}

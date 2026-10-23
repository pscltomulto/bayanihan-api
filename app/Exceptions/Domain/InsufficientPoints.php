<?php

namespace App\Exceptions\Domain;

/**
 * A wallet bucket would go below zero.
 */
class InsufficientPoints extends DomainException
{
    public function __construct(string $message = 'Not enough points for this operation.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INSUFFICIENT_POINTS';
    }
}

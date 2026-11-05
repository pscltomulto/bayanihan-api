<?php

namespace App\Exceptions\Domain;

class DisputeResolved extends DomainException
{
    public function __construct(string $message = 'This dispute is already resolved.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'DISPUTE_RESOLVED';
    }
}

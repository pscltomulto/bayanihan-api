<?php

namespace App\Exceptions\Domain;

/**
 * The pin is not within radius_m of any active barangay center.
 */
class OutsideServiceArea extends DomainException
{
    public function __construct(string $message = 'That spot is outside the area we serve.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'OUTSIDE_SERVICE_AREA';
    }

    public function status(): int
    {
        return 422;
    }
}

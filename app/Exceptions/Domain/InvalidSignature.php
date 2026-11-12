<?php

namespace App\Exceptions\Domain;

class InvalidSignature extends DomainException
{
    public function __construct(string $message = 'The webhook signature is not valid.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INVALID_SIGNATURE';
    }

    public function status(): int
    {
        return 401;
    }
}

<?php

namespace App\Exceptions\Domain;

class ConsentRequired extends DomainException
{
    public function __construct(string $message = 'Accept the Terms of Service and Privacy notice to continue.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CONSENT_REQUIRED';
    }

    public function status(): int
    {
        return 403;
    }
}

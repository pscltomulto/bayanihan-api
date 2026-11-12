<?php

namespace App\Exceptions\Domain;

class InvalidPayload extends DomainException
{
    public function __construct(string $message = 'The webhook body could not be read.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INVALID_PAYLOAD';
    }

    public function status(): int
    {
        return 400;
    }
}

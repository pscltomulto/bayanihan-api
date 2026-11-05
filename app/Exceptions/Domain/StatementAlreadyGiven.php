<?php

namespace App\Exceptions\Domain;

class StatementAlreadyGiven extends DomainException
{
    public function __construct(string $message = 'You already gave your side of this dispute.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'STATEMENT_ALREADY_GIVEN';
    }
}

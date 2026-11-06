<?php

namespace App\Exceptions\Domain;

class InvalidSplit extends DomainException
{
    public function __construct(string $message = 'A split must give each side part of the points; use release or refund instead.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INVALID_SPLIT';
    }

    public function status(): int
    {
        return 422;
    }
}

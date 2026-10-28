<?php

namespace App\Exceptions\Domain;

class ReleasedFromTask extends DomainException
{
    public function __construct(string $message = "You can't apply again to a task you dropped out of.")
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'RELEASED_FROM_TASK';
    }

    public function status(): int
    {
        return 403;
    }
}

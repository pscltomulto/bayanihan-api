<?php

namespace App\Exceptions\Domain;

class DeadlinePassed extends DomainException
{
    public function __construct(string $message = 'The deadline for this task has passed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'DEADLINE_PASSED';
    }
}

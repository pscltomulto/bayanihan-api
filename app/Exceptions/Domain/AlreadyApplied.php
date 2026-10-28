<?php

namespace App\Exceptions\Domain;

class AlreadyApplied extends DomainException
{
    public function __construct(public readonly string $applicationUlid, string $message = 'You already applied to this task.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ALREADY_APPLIED';
    }

    public function errors(): array
    {
        return ['application' => $this->applicationUlid];
    }
}

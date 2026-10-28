<?php

namespace App\Exceptions\Domain;

class ApplicationNotPending extends DomainException
{
    public function __construct(public readonly string $currentStatus, string $message = 'This application is no longer pending.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'APPLICATION_NOT_PENDING';
    }

    public function errors(): array
    {
        return ['status' => $this->currentStatus];
    }
}

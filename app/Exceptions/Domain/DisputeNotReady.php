<?php

namespace App\Exceptions\Domain;

class DisputeNotReady extends DomainException
{
    public function __construct(public readonly string $responseDueAt, string $message = 'The other side still has time to answer this dispute.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'DISPUTE_NOT_READY';
    }

    public function errors(): array
    {
        return ['response_due_at' => $this->responseDueAt];
    }
}

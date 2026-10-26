<?php

namespace App\Exceptions\Domain;

/**
 * The task's current status does not allow this change (task state machine).
 */
class InvalidTransition extends DomainException
{
    public function __construct(public readonly string $currentStatus, string $message = 'This task can no longer be changed this way.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INVALID_TRANSITION';
    }

    public function errors(): array
    {
        return ['status' => $this->currentStatus];
    }
}

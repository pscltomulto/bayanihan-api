<?php

namespace App\Exceptions\Domain;

/**
 * The current state does not allow this change: a task's status (task state
 * machine), a user's status or tier, a wallet's cash-out freeze, or a staff
 * account's active flag. currentStatus names that state; the default message
 * is the task one, so every other caller passes its own.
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

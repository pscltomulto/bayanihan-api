<?php

namespace App\Exceptions\Domain;

/**
 * Sending stops timers.chat_lock_days after the task ended; reading stays open.
 */
class ChatLocked extends DomainException
{
    public function __construct(public readonly string $lockedAt, string $message = 'This chat is closed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CHAT_LOCKED';
    }

    public function errors(): array
    {
        return ['locked_at' => $this->lockedAt];
    }
}

<?php

namespace App\Exceptions\Domain;

/**
 * The task has no worker yet, so there is nobody to chat with.
 */
class ChatNotOpen extends DomainException
{
    public function __construct(string $message = 'The chat opens when a worker is picked.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CHAT_NOT_OPEN';
    }
}

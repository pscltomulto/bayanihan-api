<?php

namespace App\Exceptions\Domain;

class CancelRequestCooldown extends DomainException
{
    public function __construct(public readonly string $retryAt, string $message = 'Your last cancel request on this task was withdrawn or declined; you can ask again later.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CANCEL_REQUEST_COOLDOWN';
    }

    public function errors(): array
    {
        return ['retry_at' => $this->retryAt];
    }
}

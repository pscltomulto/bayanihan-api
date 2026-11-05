<?php

namespace App\Exceptions\Domain;

class DisputeWindowClosed extends DomainException
{
    public function __construct(public readonly string $autoReleaseAt, string $message = 'The points were already due for release; a problem can no longer be reported.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'DISPUTE_WINDOW_CLOSED';
    }

    public function errors(): array
    {
        return ['auto_release_at' => $this->autoReleaseAt];
    }
}

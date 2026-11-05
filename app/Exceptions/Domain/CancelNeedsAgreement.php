<?php

namespace App\Exceptions\Domain;

class CancelNeedsAgreement extends DomainException
{
    public function __construct(public readonly string $noStartAt, string $message = 'The worker has to agree before this task can be cancelled.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CANCEL_NEEDS_AGREEMENT';
    }

    public function errors(): array
    {
        return ['no_start_at' => $this->noStartAt];
    }
}

<?php

namespace App\Exceptions\Domain;

use App\Enums\ApplicationsClosedReason;

class ApplicationsClosed extends DomainException
{
    public function __construct(public readonly ApplicationsClosedReason $reason, string $message = 'This task is no longer taking applications.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'APPLICATIONS_CLOSED';
    }

    public function errors(): array
    {
        return ['reason' => $this->reason->value];
    }
}

<?php

namespace App\Exceptions\Domain;

class CancelRequestPending extends DomainException
{
    public function __construct(public readonly string $requestedBy, string $message = 'The other side already asked to cancel; accept their request instead.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CANCEL_REQUEST_PENDING';
    }

    public function errors(): array
    {
        return ['requested_by' => $this->requestedBy];
    }
}

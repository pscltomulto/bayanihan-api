<?php

namespace App\Exceptions\Domain;

class RatingClosed extends DomainException
{
    public function __construct(public readonly string $rateUntil, string $message = 'Rating for this task has closed.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'RATING_CLOSED';
    }

    public function errors(): array
    {
        return ['rate_until' => $this->rateUntil];
    }
}

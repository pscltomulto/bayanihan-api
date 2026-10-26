<?php

namespace App\Exceptions\Domain;

/**
 * A count limit from the limits setting is already used up (open tasks, photos, ...).
 */
class LimitReached extends DomainException
{
    public function __construct(public readonly string $limit, public readonly int $max, string $message = 'You have reached the limit for this.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'LIMIT_REACHED';
    }

    public function errors(): array
    {
        return ['limit' => $this->limit, 'max' => $this->max];
    }
}

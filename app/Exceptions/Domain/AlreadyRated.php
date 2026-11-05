<?php

namespace App\Exceptions\Domain;

class AlreadyRated extends DomainException
{
    public function __construct(public readonly string $ratedAt, string $message = 'You already rated this task.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ALREADY_RATED';
    }

    public function errors(): array
    {
        return ['rated_at' => $this->ratedAt];
    }
}

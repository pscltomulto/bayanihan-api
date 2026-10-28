<?php

namespace App\Exceptions\Domain;

class WorkerUnavailable extends DomainException
{
    public function __construct(string $message = "This worker can't take tasks right now.")
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'WORKER_UNAVAILABLE';
    }
}

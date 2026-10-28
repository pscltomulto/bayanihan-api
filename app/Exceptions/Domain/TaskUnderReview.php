<?php

namespace App\Exceptions\Domain;

class TaskUnderReview extends DomainException
{
    public function __construct(string $message = 'This task is under review.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'TASK_UNDER_REVIEW';
    }
}

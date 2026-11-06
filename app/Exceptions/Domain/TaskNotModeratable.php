<?php

namespace App\Exceptions\Domain;

class TaskNotModeratable extends DomainException
{
    public function __construct(string $message = 'This task cannot be moderated that way in its current state.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'TASK_NOT_MODERATABLE';
    }
}

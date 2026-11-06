<?php

namespace App\Exceptions\Domain;

class LastOwner extends DomainException
{
    public function __construct(string $message = 'The last active owner cannot be demoted or deactivated.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'LAST_OWNER';
    }
}

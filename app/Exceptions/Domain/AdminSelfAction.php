<?php

namespace App\Exceptions\Domain;

class AdminSelfAction extends DomainException
{
    public function __construct(string $message = 'Your own account — another staff member must act.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ADMIN_SELF_ACTION';
    }

    public function status(): int
    {
        return 403;
    }
}

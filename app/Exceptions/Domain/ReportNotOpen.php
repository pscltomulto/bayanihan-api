<?php

namespace App\Exceptions\Domain;

class ReportNotOpen extends DomainException
{
    public function __construct(string $message = 'There are no open reports on this item.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'REPORT_NOT_OPEN';
    }
}

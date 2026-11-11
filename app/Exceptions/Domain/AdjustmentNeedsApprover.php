<?php

namespace App\Exceptions\Domain;

class AdjustmentNeedsApprover extends DomainException
{
    public function __construct(string $message = 'This adjustment needs a second approval, but no other staff member can approve it, and the user is linked to a staff account.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'ADJUSTMENT_NEEDS_APPROVER';
    }
}

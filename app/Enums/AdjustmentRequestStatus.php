<?php

namespace App\Enums;

enum AdjustmentRequestStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Executed = 'executed';
}

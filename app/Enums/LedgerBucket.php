<?php

namespace App\Enums;

enum LedgerBucket: string
{
    case Available = 'available';
    case Locked = 'locked';
    case PendingCashOut = 'pending_cash_out';
}

<?php

namespace App\Enums;

enum CashOutStatus: string
{
    case Requested = 'requested';
    case Processing = 'processing';
    case Paid = 'paid';
    case Failed = 'failed';
    case Reversed = 'reversed';
}

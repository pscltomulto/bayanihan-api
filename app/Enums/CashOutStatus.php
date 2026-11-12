<?php

namespace App\Enums;

enum CashOutStatus: string
{
    case Requested = 'requested';
    case Held = 'held';
    case Processing = 'processing';
    case Paid = 'paid';
    case Failed = 'failed';
    case Reversed = 'reversed';
}

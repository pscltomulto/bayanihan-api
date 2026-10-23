<?php

namespace App\Enums;

enum LedgerType: string
{
    case CashIn = 'cash_in';
    case EscrowLock = 'escrow_lock';
    case EscrowRelease = 'escrow_release';
    case TaskPayout = 'task_payout';
    case PlatformFee = 'platform_fee';
    case Refund = 'refund';
    case CashOut = 'cash_out';
    case CashOutFee = 'cash_out_fee';
    case CashOutReversal = 'cash_out_reversal';
    case Adjustment = 'adjustment';
}

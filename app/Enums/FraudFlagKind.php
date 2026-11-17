<?php

namespace App\Enums;

enum FraudFlagKind: string
{
    case PairTrading = 'pair_trading';
    case FastCashOut = 'fast_cash_out';
    case AdjustmentSplit = 'adjustment_split';
}

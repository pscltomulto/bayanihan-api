<?php

namespace App\Enums;

enum FraudFlagStatus: string
{
    case Open = 'open';
    case Cleared = 'cleared';
    case Actioned = 'actioned';
}

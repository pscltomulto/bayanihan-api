<?php

namespace App\Enums;

enum DisputeReason: string
{
    case NotDone = 'not_done';
    case PoorQuality = 'poor_quality';
    case NoShow = 'no_show';
    case WrongTask = 'wrong_task';
    case Unsafe = 'unsafe';
    case Other = 'other';
}

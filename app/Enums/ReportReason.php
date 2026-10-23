<?php

namespace App\Enums;

enum ReportReason: string
{
    case Prohibited = 'prohibited';
    case Scam = 'scam';
    case Harassment = 'harassment';
    case Fake = 'fake';
    case Spam = 'spam';
    case Unsafe = 'unsafe';
    case Other = 'other';
}

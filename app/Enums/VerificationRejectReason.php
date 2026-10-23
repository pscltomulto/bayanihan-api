<?php

namespace App\Enums;

enum VerificationRejectReason: string
{
    case Blurry = 'blurry';
    case NameMismatch = 'name_mismatch';
    case Expired = 'expired';
    case Underage = 'underage';
    case Other = 'other';
}

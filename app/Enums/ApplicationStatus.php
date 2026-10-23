<?php

namespace App\Enums;

enum ApplicationStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case NotSelected = 'not_selected';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case Released = 'released';
}

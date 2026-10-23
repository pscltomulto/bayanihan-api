<?php

namespace App\Enums;

enum DisputeStatus: string
{
    case Open = 'open';
    case AwaitingResponse = 'awaiting_response';
    case Resolved = 'resolved';
}

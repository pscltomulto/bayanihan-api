<?php

namespace App\Enums;

enum ReportAction: string
{
    case Hidden = 'hidden';
    case Warned = 'warned';
    case Suspended = 'suspended';
    case None = 'none';
}

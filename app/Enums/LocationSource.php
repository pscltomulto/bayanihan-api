<?php

namespace App\Enums;

enum LocationSource: string
{
    case Gps = 'gps';
    case Manual = 'manual';
}

<?php

namespace App\Enums;

enum TaskModeration: string
{
    case Clean = 'clean';
    case Held = 'held';
    case Hidden = 'hidden';
}

<?php

namespace App\Enums;

enum ModerationAction: string
{
    case Block = 'block';
    case Review = 'review';
}

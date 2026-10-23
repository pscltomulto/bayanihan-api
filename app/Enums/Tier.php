<?php

namespace App\Enums;

enum Tier: int
{
    case PhoneVerified = 0;
    case ProfileComplete = 1;
    case IdVerified = 2;
}

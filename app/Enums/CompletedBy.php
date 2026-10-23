<?php

namespace App\Enums;

enum CompletedBy: string
{
    case Poster = 'poster';
    case AutoRelease = 'auto_release';
    case Admin = 'admin';
}

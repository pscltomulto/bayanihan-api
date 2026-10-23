<?php

namespace App\Enums;

enum ApplicationsClosedReason: string
{
    case Full = 'full';
    case PosterClosed = 'poster_closed';
    case Accepted = 'accepted';
}

<?php

namespace App\Enums;

enum StandingReason: string
{
    case PosterCancelled = 'poster_cancelled';
    case WorkerDropout = 'worker_dropout';
}

<?php

namespace App\Enums;

enum TaskCancelReason: string
{
    case PosterCancelled = 'poster_cancelled';
    case Expired = 'expired';
    case Mutual = 'mutual';
    case NoStart = 'no_start';
    case DisputeRefund = 'dispute_refund';
    case AdminRemoved = 'admin_removed';
    case WorkerDropout = 'worker_dropout';
}

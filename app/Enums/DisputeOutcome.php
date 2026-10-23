<?php

namespace App\Enums;

enum DisputeOutcome: string
{
    case ReleaseWorker = 'release_worker';
    case RefundPoster = 'refund_poster';
    case Split = 'split';
}

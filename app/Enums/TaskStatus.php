<?php

namespace App\Enums;

enum TaskStatus: string
{
    case Open = 'open';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case ProofSubmitted = 'proof_submitted';
    case Disputed = 'disputed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}

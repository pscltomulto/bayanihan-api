<?php

namespace App\Enums;

enum NotificationKind: string
{
    case NewApplicant = 'new_applicant';
    case ApplicationsFull = 'applications_full';
    case QuestionReceived = 'question_received';
    case ApplicantWithdrew = 'applicant_withdrew';
    case PickReminder = 'pick_reminder';
    case Accepted = 'accepted';
    case NotSelected = 'not_selected';
    case TaskStarted = 'task_started';
    case ProofSubmitted = 'proof_submitted';
    case AutoReleaseSoon = 'auto_release_soon';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case TaskReopened = 'task_reopened';
    case TaskExpired = 'task_expired';
    case NewMessage = 'new_message';
    case DisputeOpened = 'dispute_opened';
    case DisputeResolved = 'dispute_resolved';
    case CashInPaid = 'cash_in_paid';
    case CashOutPaid = 'cash_out_paid';
    case CashOutFailed = 'cash_out_failed';
    case VerificationResult = 'verification_result';
    case RateReminder = 'rate_reminder';
    case NewSignIn = 'new_sign_in';
    case StandingLowered = 'standing_lowered';
    case CancelRequested = 'cancel_requested';
    case AccountWarning = 'account_warning';
    case PayoutAccountAdded = 'payout_account_added';
}

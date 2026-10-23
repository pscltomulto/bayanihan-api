<?php

namespace App\Enums;

enum AdminAction: string
{
    case VerifyApprove = 'verify_approve';
    case VerifyReject = 'verify_reject';
    case DisputeResolve = 'dispute_resolve';
    case ReportDismiss = 'report_dismiss';
    case TaskHide = 'task_hide';
    case TaskRestore = 'task_restore';
    case UserWarn = 'user_warn';
    case UserSuspend = 'user_suspend';
    case UserReinstate = 'user_reinstate';
    case UserNote = 'user_note';
    case Refund = 'refund';
    case Adjustment = 'adjustment';
    case PayoutRetry = 'payout_retry';
    case CashOutFreeze = 'cash_out_freeze';
    case SettingChange = 'setting_change';
    case RoleChange = 'role_change';
}

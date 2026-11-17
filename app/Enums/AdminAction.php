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
    case PayoutRefund = 'payout_refund';
    case CashOutFreeze = 'cash_out_freeze';
    case SettingChange = 'setting_change';
    case RoleChange = 'role_change';
    case TaskApprove = 'task_approve';
    case TaskRemove = 'task_remove';
    case UserTierReset = 'user_tier_reset';
    case CashOutUnfreeze = 'cash_out_unfreeze';
    case AdjustmentRequest = 'adjustment_request';
    case AdjustmentApprove = 'adjustment_approve';
    case AdjustmentReject = 'adjustment_reject';
    case FraudClear = 'fraud_clear';
    case FraudAction = 'fraud_action';
    case ModerationWordChange = 'moderation_word_change';
    case CategoryChange = 'category_change';
    case BarangayChange = 'barangay_change';
    case StaffCreate = 'staff_create';
    case StaffDeactivate = 'staff_deactivate';
    case StaffTwoFactorReset = 'staff_two_factor_reset';
    case StaffReactivate = 'staff_reactivate';
    case StaffLink = 'staff_link';
    case StaffUnlink = 'staff_unlink';
    case StaffPasswordReset = 'staff_password_reset';
    case StaffPasswordChange = 'staff_password_change';
    case SensitiveView = 'sensitive_view';
    case PayoutRelease = 'payout_release';
    case PayoutReprocess = 'payout_reprocess';
}

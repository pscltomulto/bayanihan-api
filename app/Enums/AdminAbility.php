<?php

namespace App\Enums;

/**
 * One case per row of the owner-approved role matrix (decision 0008, Q5).
 * Who holds each ability is AdminRole::can.
 */
enum AdminAbility: string
{
    case Dashboard = 'dashboard';
    case VerificationsReview = 'verifications.review';
    case DisputesView = 'disputes.view';
    case DisputesResolve = 'disputes.resolve';
    case ReportsModerate = 'reports.moderate';
    case UsersView = 'users.view';
    case UsersWarn = 'users.warn';
    case UsersSuspend = 'users.suspend';
    case UsersResetTier = 'users.reset_tier';
    case UsersNote = 'users.note';
    case TasksRemove = 'tasks.remove';
    case MoneyView = 'money.view';
    case AdjustmentsRequest = 'adjustments.request';
    case AdjustmentsApprove = 'adjustments.approve';
    case PayoutsManage = 'payouts.manage';
    case FraudManage = 'fraud.manage';
    case SettingsView = 'settings.view';
    case SettingsEdit = 'settings.edit';
    case ModerationWordsEdit = 'moderation_words.edit';
    case ReferenceDataEdit = 'reference_data.edit';
    case StaffManage = 'staff.manage';
    case LogsView = 'logs.view';
    case LogsViewAll = 'logs.view_all';
    case OpsView = 'ops.view';
    case OpsManage = 'ops.manage';
}

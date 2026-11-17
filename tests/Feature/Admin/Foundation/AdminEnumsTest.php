<?php

use App\Enums\AdminAbility;
use App\Enums\AdminAction;
use App\Enums\AdminRole;
use App\Enums\FraudFlagKind;
use App\Enums\NotificationKind;
use Tests\Support\AdminFixtures as AF;

/*
| Plan task 1: the AdminAction values of all of Phase 8, the AdminAbility
| enum (one case per row of the approved role matrix, Q5) and
| AdminRole::can, checked against the hand-written AdminFixtures::ROLE_MATRIX.
*/

const PHASE_8_ADMIN_ACTIONS = [
    'task_approve', 'task_remove', 'user_tier_reset', 'cash_out_unfreeze', 'adjustment_request', 'adjustment_approve',
    'adjustment_reject', 'fraud_clear', 'moderation_word_change', 'category_change', 'barangay_change', 'staff_create',
    'staff_deactivate', 'staff_two_factor_reset', 'sensitive_view',
];

/** Added in the 8b build (lead decisions on plan task 16, Q4): staff link, unlink, reactivate and password reset. */
const PHASE_8B_STAFF_ADMIN_ACTIONS = ['staff_reactivate', 'staff_link', 'staff_unlink', 'staff_password_reset'];

/** Added in 8b fix round 1: a flag marked actioned for a user already frozen or suspended (E2), a staff member's own password change (F1). */
const PHASE_8B_FIX_ADMIN_ACTIONS = ['fraud_action', 'staff_password_change'];

/** Added in Phase 9 (plan task 1): staff refunding a failed or held payout. */
const PHASE_9_ADMIN_ACTIONS = ['payout_refund'];

/** Added in Phase 9b (plan task 12, decision 0009 #49): staff releasing a held payout and reprocessing a stuck payout's events. */
const PHASE_9B_ADMIN_ACTIONS = ['payout_release', 'payout_reprocess'];

const PHASE_1_ADMIN_ACTIONS = [
    'verify_approve', 'verify_reject', 'dispute_resolve', 'report_dismiss', 'task_hide', 'task_restore', 'user_warn',
    'user_suspend', 'user_reinstate', 'user_note', 'refund', 'adjustment', 'payout_retry', 'cash_out_freeze',
    'setting_change', 'role_change',
];

it('has the 16 original admin actions, the 15 Phase 8 ones, the 4 staff ones of 8b, the 8b fix round ones, payout_refund (Phase 9) and the two 9b payout actions, and nothing else', function () {
    expect(array_map(fn (AdminAction $a) => $a->value, AdminAction::cases()))
        ->toEqualCanonicalizing([...PHASE_1_ADMIN_ACTIONS, ...PHASE_8_ADMIN_ACTIONS, ...PHASE_8B_STAFF_ADMIN_ACTIONS, ...PHASE_8B_FIX_ADMIN_ACTIONS, ...PHASE_9_ADMIN_ACTIONS, ...PHASE_9B_ADMIN_ACTIONS]);
});

it('keeps every admin action within the VARCHAR(32) action column', function () {
    foreach (AdminAction::cases() as $action) {
        expect(strlen($action->value))->toBeLessThanOrEqual(32);
    }
});

it('has one ability per row of the approved role matrix, and no other', function () {
    expect(array_map(fn (AdminAbility $a) => $a->value, AdminAbility::cases()))
        ->toEqualCanonicalizing(array_keys(AF::ROLE_MATRIX));
});

it('answers AdminRole::can exactly as the hand-written matrix says (:dataset)', function (string $ability, string $role) {
    expect(AdminRole::from($role)->can(AdminAbility::from($ability)))->toBe(AF::ROLE_MATRIX[$ability][$role]);
})->with(function () {
    foreach (AF::ROLE_MATRIX as $ability => $roles) {
        foreach (array_keys($roles) as $role) {
            yield "{$role} {$ability}" => [$ability, $role];
        }
    }
});

it('gives the owner every ability', function () {
    foreach (AdminAbility::cases() as $ability) {
        expect(AdminRole::Owner->can($ability))->toBeTrue($ability->value);
    }
});

it('keeps fee settings and staff accounts owner-only', function () {
    expect(AdminRole::Admin->can(AdminAbility::from('settings.edit')))->toBeFalse()
        ->and(AdminRole::Admin->can(AdminAbility::from('staff.manage')))->toBeFalse()
        ->and(AdminRole::Moderator->can(AdminAbility::from('settings.edit')))->toBeFalse()
        ->and(AdminRole::Moderator->can(AdminAbility::from('staff.manage')))->toBeFalse();
});

it('lets a moderator read disputes but never rule, suspend or see money', function () {
    $moderator = AdminRole::Moderator;

    expect($moderator->can(AdminAbility::from('disputes.view')))->toBeTrue()
        ->and($moderator->can(AdminAbility::from('disputes.resolve')))->toBeFalse()
        ->and($moderator->can(AdminAbility::from('users.warn')))->toBeTrue()
        ->and($moderator->can(AdminAbility::from('users.suspend')))->toBeFalse()
        ->and($moderator->can(AdminAbility::from('money.view')))->toBeFalse()
        ->and($moderator->can(AdminAbility::from('logs.view_all')))->toBeFalse();
});

it('has the account_warning notification kind (Q10)', function () {
    expect(NotificationKind::from('account_warning'))->toBe(NotificationKind::AccountWarning);
});

it('has the 9b fraud flag kinds: pair trading, fast cash-out and the adjustment split (decision 0009 Q14)', function () {
    expect(array_map(fn (FraudFlagKind $kind) => $kind->value, FraudFlagKind::cases()))
        ->toEqualCanonicalizing(['pair_trading', 'fast_cash_out', 'adjustment_split']);
});

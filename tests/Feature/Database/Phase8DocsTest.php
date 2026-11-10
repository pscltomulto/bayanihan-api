<?php

/*
| Doc checks for plan task 10 (Q25, 8a part): database.md and spec §5.10
| describe the 8a changes, and decision 0008 records the owner's answers.
| The fees.rate_percent and barangays.municipality fixes (D1, D2) are
| checked with 8b (task 18).
*/

function phase8Doc(string $path): string
{
    return (string) file_get_contents(base_path($path));
}

function phase8Section(string $doc, string $heading): string
{
    $start = strpos($doc, $heading);
    expect($start)->not->toBeFalse("Section [{$heading}] is missing");
    $level = strspn($heading, '#');
    $rest = substr($doc, (int) $start + strlen($heading));
    $end = preg_match('/\n#{1,'.$level.'} /', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($rest);

    return substr($rest, 0, $end);
}

it('documents the two new admin_users columns in database.md', function () {
    expect(phase8Section(phase8Doc('docs/database.md'), '### `admin_users`'))
        ->toContain('two_factor_confirmed_at')
        ->toContain('password_changed_at');
});

it('lists the 8a admin actions in the admin_logs section of database.md', function () {
    $section = phase8Section(phase8Doc('docs/database.md'), '### `admin_logs`');

    foreach (['task_approve', 'task_remove', 'user_tier_reset', 'sensitive_view'] as $action) {
        expect($section)->toContain("`{$action}`");
    }
});

it('lists account_warning among the notification kinds in database.md', function () {
    expect(phase8Doc('docs/database.md'))->toMatch('/Values of `kind`:[^\n]*`account_warning`/');
});

it('documents the Phase 8 settings with their values in database.md', function () {
    expect(phase8Doc('docs/database.md'))
        ->toContain('"adjustment_approval_over":1000')
        ->toContain('"adjustment_request_hours":72');
});

it('states the console sign-in, roles and self-action rules in spec section 5.10', function () {
    $console = phase8Section(phase8Doc('docs/spec.md'), '### 5.10 Admin console');

    expect($console)->toContain('30 minutes')
        ->toContain('recovery code')
        ->toContain('linked')
        ->toContain('sensitive_view')
        ->toContain('account_warning')
        ->toContain('admin_removed');
});

it('records the Phase 8 decisions in decision 0008', function () {
    $files = glob(base_path('docs/decisions/0008-*.md')) ?: [];
    expect($files)->toHaveCount(1);
    $decision = (string) file_get_contents($files[0]);

    foreach (range(1, 25) as $q) {
        expect($decision)->toContain("Q{$q}");
    }

    expect($decision)->toContain('ADMIN_SELF_ACTION')
        ->toContain('8a')
        ->toContain('laravel/fortify')
        ->toContain('Lock order');
});

/*
| Plan task 18 (Q25, 8b part): database.md documents the 8b tables, column,
| actions and settings and the D1/D2 fixes; spec §5.10 states the second
| approval rule and the fraud rule split; BUILD_PLAN notes the 8a/8b split
| and what moved to Phase 9; decision 0008 has an 8b section.
*/

it('documents adjustment_requests and fraud_flags with their columns in database.md', function () {
    $doc = phase8Doc('docs/database.md');

    expect(phase8Section($doc, '### `adjustment_requests`'))
        ->toContain('requested_by')->toContain('decided_by')->toContain('idempotency_key')->toContain('expires_at')
        ->toContain('`pending`')->toContain('`executed`')->toContain('`expired`');
    expect(phase8Section($doc, '### `fraud_flags`'))
        ->toContain('pair_trading')->toContain('dedupe_key')->toContain('other_user_id')->toContain('reviewed_by');
});

it('documents disputes.sla_alerted_at in database.md', function () {
    expect(phase8Section(phase8Doc('docs/database.md'), '### `disputes`'))->toContain('sla_alerted_at');
});

it('fixes D1 and D2 in database.md: fees.rate_percent, barangays in dumaguete', function () {
    $doc = phase8Doc('docs/database.md');

    expect($doc)->toContain('"rate_percent":5')
        ->not->toContain('"rate":0.05')
        ->and(phase8Section($doc, '### `barangays`'))->toContain('dumaguete')->not->toContain('bongao');
});

it('documents the fraud settings in database.md', function () {
    expect(phase8Doc('docs/database.md'))->toContain('"pair_tasks":3')->toContain('"pair_days":30');
});

it('states the second approval and the Phase 9 split of the fraud rule in spec section 5.10', function () {
    $console = phase8Section(phase8Doc('docs/spec.md'), '### 5.10 Admin console');

    expect($console)->toContain('adjustment_approval_over')
        ->toContain('eligible')
        ->toContain('72 hours')
        ->toContain('Phase 9');
});

it('notes the 8a / 8b split and what moved to Phase 9 in BUILD_PLAN', function () {
    $plan = phase8Doc('docs/BUILD_PLAN.md');

    expect($plan)->toContain('8a')->toContain('8b')
        ->toMatch('/[Rr]etry[^\n]*Phase 9|Phase 9[^\n]*[Rr]etry/');
});

it('records an 8b section in decision 0008', function () {
    $files = glob(base_path('docs/decisions/0008-*.md')) ?: [];
    $decision = (string) file_get_contents($files[0]);

    expect($decision)->toMatch('/^## 8b[^\n]*$/m')
        ->toContain('adjustment_requests')
        ->toContain('fraud_flags')
        ->toContain('sla_alerted_at');
});

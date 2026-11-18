<?php

/*
| Doc checks for plan task 11 (9a): database.md, spec.md, BUILD_PLAN.md,
| decision 0009 and the README describe the Phase 9a changes (D3–D16, Q1–Q16).
*/

function phase9Doc(string $path): string
{
    $file = base_path($path);
    expect(is_file($file))->toBeTrue("{$path} is missing");

    return (string) file_get_contents($file);
}

function phase9Section(string $doc, string $heading): string
{
    $start = strpos($doc, $heading);
    expect($start)->not->toBeFalse("Section [{$heading}] is missing");
    $level = strspn($heading, '#');
    $rest = substr($doc, (int) $start + strlen($heading));
    $end = preg_match('/\n#{1,'.$level.'} /', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($rest);

    return substr($rest, 0, $end);
}

it('records the owner\'s Phase 9 answers, the lock order and the state machines in decision 0009', function () {
    $doc = phase9Doc('docs/decisions/0009-phase-9-payments.md');

    foreach (['Q1', 'Q2', 'Q3', 'Q4', 'Q5', 'Q6', 'Q7', 'Q8', 'Q9', 'Q10', 'Q11', 'Q12', 'Q13', 'Q14', 'Q15', 'Q16'] as $question) {
        expect($doc)->toMatch('/\b'.$question.'\b/');
    }

    expect($doc)->toContain('payout:{')
        ->toContain('invalid:{ulid}')
        ->toContain('held')
        ->toContain('lockForPayout')
        ->toMatch('/lock order/i');
});

it('documents the new payout_accounts columns in database.md', function () {
    expect(phase9Section(phase9Doc('docs/database.md'), '### `payout_accounts`'))->toContain('ulid')->toContain('default_key');
});

it('documents the new cash_ins columns in database.md', function () {
    expect(phase9Section(phase9Doc('docs/database.md'), '### `cash_ins`'))->toContain('request_key')->toContain('expires_at')->toContain('failure_reason');
});

it('documents the new cash_outs columns and the held status in database.md', function () {
    $section = phase9Section(phase9Doc('docs/database.md'), '### `cash_outs`');

    foreach (['request_key', 'attempt', 'attempted_at', 'outcome_unknown', 'failed_at', 'held_reason', 'reversed_at', 'held'] as $word) {
        expect($section)->toContain($word);
    }
});

it('documents the webhook attempts, event_ref and invalid:{ulid} ids in database.md', function () {
    expect(phase9Section(phase9Doc('docs/database.md'), '### `payment_webhooks`'))->toContain('attempts')->toContain('event_ref')->toContain('invalid:');
});

it('documents users.reverify_required_at in database.md', function () {
    expect(phase9Section(phase9Doc('docs/database.md'), '### `users`'))->toContain('reverify_required_at');
});

it('lists the Phase 9 settings with their defaults in database.md', function () {
    $doc = phase9Doc('docs/database.md');

    foreach (['"cash_in_max":10000', '"cash_in_daily_max":20000', '"max_pending_cash_ins":3', '"cash_out_max":10000', '"max_payout_accounts":3', '"payout_max_retries":3', '"cash_in_expiry_minutes":60', '"payout_account_cooldown_hours":24', '"failed_payout_refund_hours":24', '"fast_cash_out_hours":24'] as $setting) {
        expect($doc)->toContain($setting);
    }
});

it('states the 90-day re-verification rule and that a held cash-out shows as processing in spec.md', function () {
    $doc = phase9Doc('docs/spec.md');

    expect($doc)->toMatch('/90 days.{0,300}re-?verif|re-?verif.{0,300}90 days/is')
        ->toMatch('/held.{0,300}processing|processing.{0,300}held/is');
});

it('notes the 9a / 9b split in BUILD_PLAN.md', function () {
    expect(phase9Doc('docs/BUILD_PLAN.md'))->toContain('9a')->toContain('9b');
});

it('explains testing payments on staging with the fake account numbers in the README', function () {
    $section = phase9Section(phase9Doc('README.md'), '## Testing payments on staging');

    expect($section)->toContain('0000')->toContain('1111')->toContain('2222');
});

/*
| Doc checks for plan task 16 (9b): decision 0009 gains a 9b section, the spec's
| console and fraud rows describe the payout tools and the live fast cash-out
| rule, database.md the new kinds, actions and held reasons, BUILD_PLAN an "as
| built" note and the O8 Phase 10 note. R1: a dormant account's cash-outs are
| held (all of them, not only the first) until staff review.
*/

it('records the 9b build decisions in decision 0009', function () {
    $doc = phase9Doc('docs/decisions/0009-phase-9-payments.md');
    $section = phase9Section($doc, '## 9b');

    foreach (['retry', 'refund', 'release', 'reprocess', 'fast_cash_out', 'fraud_review', 'adjustment_split', 'settlementReport', 'payout_release', 'payout_reprocess', 'CASH_OUT_NOT_RETRYABLE', 'payouts.manage'] as $word) {
        expect($section)->toContain($word);
    }

    expect($section)->toMatch('/\bO7\b/')->toMatch('/\bO9\b/');
});

it('records owner note O8 in decision 0009 and as a Phase 10 item in BUILD_PLAN', function () {
    expect(phase9Doc('docs/decisions/0009-phase-9-payments.md'))->toMatch('/\bO8\b.{0,400}post/is');
    expect(phase9Section(phase9Doc('docs/BUILD_PLAN.md'), '## Phase 10'))->toMatch('/dormant|re-?verif/i')->toMatch('/post/i');
});

it('adds an "as built" note for 9b to the Phase 9 section of BUILD_PLAN', function () {
    expect(phase9Section(phase9Doc('docs/BUILD_PLAN.md'), '## Phase 9'))->toMatch('/as built,\s*9b/i');
});

it('describes the payout tools and the settlement comparison in the spec\'s Money row, no longer as coming in 9b', function () {
    $section = phase9Section(phase9Doc('docs/spec.md'), '### 5.10 Admin console');
    $money = collect(explode("\n", $section))->first(fn (string $line) => str_starts_with($line, '| Money'));

    expect($money)->not->toBeNull()
        ->toMatch('/retry/i')->toMatch('/refund/i')->toMatch('/release/i')->toMatch('/settlement/i')
        ->not->toContain('ship with Phase 9b')
        ->not->toContain('empty until Phase 9');
});

it('describes the fast cash-out rule as live in the spec\'s Fraud rows', function () {
    $doc = phase9Doc('docs/spec.md');
    $section = phase9Section($doc, '### 5.10 Admin console');
    $fraud = collect(explode("\n", $section))->first(fn (string $line) => str_starts_with($line, '| Fraud flags'));
    $checks = collect(explode("\n", phase9Section($doc, '## 6. Trust, safety and content policy')))->first(fn (string $line) => str_starts_with($line, '| Fraud checks'));

    expect($fraud)->toContain('fast')->not->toContain('ships with Phase 9b')
        ->and($checks)->toMatch('/cash-out request/i')->not->toContain('Phase 9b')
        ->and($doc)->not->toContain('ships with Phase 9b');
});

it('says a dormant account\'s cash-outs are held until staff review, not only the first (R1)', function () {
    $spec = phase9Doc('docs/spec.md');
    $vue = phase9Doc('resources/js/Pages/Admin/Verifications/Show.vue');

    expect($spec)->toContain('cash-outs are held')
        ->not->toMatch('/first cash-out is held/i')
        ->not->toMatch('/holds the account\'s first cash-out/i')
        ->and($vue)->toContain('cash-outs are held')
        ->not->toMatch('/first cash-out is held/i');
});

it('documents the 9b kinds, actions, held reasons and ability in database.md', function () {
    $doc = phase9Doc('docs/database.md');

    expect(phase9Section($doc, '### `cash_outs`'))->toContain('fraud_review')->toContain('dormant_review')->toContain('provider_unavailable')
        ->and(phase9Section($doc, '### `fraud_flags`'))->toContain('fast_cash_out')->toContain('adjustment_split')
        ->and(phase9Section($doc, '### `admin_logs`'))->toContain('payout_release')->toContain('payout_reprocess')->toContain('payout_retry')
        ->and($doc)->toContain('payouts.manage');
});

/*
| 9b fix round 1 (J11): decision 0009 records the round's decisions, database.md
| the new error code and details.source, BUILD_PLAN the real-driver refund check.
*/

it('records the 9b fix round 1 decisions in decision 0009', function () {
    $section = phase9Section(phase9Doc('docs/decisions/0009-phase-9-payments.md'), '## 9b fix round 1');

    foreach (['provider_ref', 'unknown_ref', 'CASH_OUT_NOT_REFUNDABLE_YET', 'FAILURE_WAIT_MINUTES', 'no_ref', 'source', 'REVIEW_HOLDS', 'task_payout'] as $word) {
        expect($section)->toContain($word);
    }

    foreach (['N1', 'N2', 'D1', 'D2', 'D4'] as $decision) {
        expect($section)->toMatch('/\b'.$decision.'\b/');
    }
});

it('documents the refund wait and the fast cash-out flag source in database.md', function () {
    $doc = phase9Doc('docs/database.md');

    expect(phase9Section($doc, '### `cash_outs`'))->toContain('CASH_OUT_NOT_REFUNDABLE_YET');
    expect($doc)->toMatch('/"source"/')->toContain('`sweep`');
});

it('asks for the provider\'s payout status before refunding a failed payout once a real driver exists', function () {
    expect(phase9Section(phase9Doc('docs/BUILD_PLAN.md'), '## Phase 9'))->toMatch('/before any real driver.{0,200}payout status/is');
});

/*
| 9b fix round 2 (K9): decision 0009 records K1–K7 and L5, database.md the
| retry wait's error code, BUILD_PLAN the widened real-driver check and the
| spec the waits and the reinstatement step-up.
*/

it('records the 9b fix round 2 decisions in decision 0009', function () {
    $section = phase9Section(phase9Doc('docs/decisions/0009-phase-9-payments.md'), '## 9b fix round 2');

    foreach (['CASH_OUT_NOT_RETRYABLE_YET', 'failed_at', 'reinstate', 'held_reason', 'report()', 'releasable()', 'IS NULL'] as $word) {
        expect($section)->toContain($word);
    }

    foreach (['K1', 'K2', 'K3', 'K4', 'K5', 'K6', 'K7', 'L5'] as $item) {
        expect($section)->toMatch('/\b'.$item.'\b/');
    }
});

it('documents the retry wait in database.md and the waits and the reinstatement step-up in the spec', function () {
    expect(phase9Section(phase9Doc('docs/database.md'), '### `cash_outs`'))->toContain('CASH_OUT_NOT_RETRYABLE_YET')->toContain('CASH_OUT_NOT_REFUNDABLE_YET');
    expect(phase9Doc('docs/spec.md'))->toContain('only 30 minutes after it failed')->toContain('latest failure')->toContain('reinstating a user');
});

it('asks for every earlier attempt\'s payout status before a retry or refund once a real driver exists', function () {
    expect(phase9Section(phase9Doc('docs/BUILD_PLAN.md'), '## Phase 9'))
        ->toMatch('/before any real driver.{0,200}every earlier attempt\'s ref before a staff or auto retry or refund/is')
        ->toContain('refs are never reused across attempts');
});

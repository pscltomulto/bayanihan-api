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

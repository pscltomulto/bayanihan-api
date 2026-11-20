<?php

/*
| Doc checks for Phase 10 plan task 12: spec §2, §5 and §8, database.md,
| docs/ops.md, BUILD_PLAN.md and decision 0010 describe what 10a and 10b
| built. The 10a verifier found spec, database.md and BUILD_PLAN never
| updated for 10a; these checks cover 10a as built (report-10a): backups
| need a bucket AND the maintenance account; a purged image answers 410
| "Image deleted."; Pulse is on unless PULSE_ENABLED is false.
|
| Contract (where the words were open): sections are found by their existing
| headings; a setting is named by its full key (`timers.id_image_purge_days`)
| and listed in database.md's settings JSON as "key":default; the BUILD_PLAN
| notes start "As built, 10a" and "As built, 10b" inside "## Phase 10".
*/

function phase10Doc(string $path): string
{
    $file = base_path($path);
    expect(is_file($file))->toBeTrue("{$path} is missing");

    return (string) file_get_contents($file);
}

function phase10Section(string $doc, string $heading): string
{
    $start = strpos($doc, $heading);
    expect($start)->not->toBeFalse("Section [{$heading}] is missing");
    $level = strspn($heading, '#');
    $rest = substr($doc, (int) $start + strlen($heading));
    $end = preg_match('/\n#{1,'.$level.'} /', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($rest);

    return substr($rest, 0, $end);
}

// --- spec.md ----------------------------------------------------------------------------------

it('states the O8 posting rule in spec §2 with its error code', function () {
    expect(phase10Section(phase10Doc('docs/spec.md'), '## 2. Users and roles'))
        ->toContain('ACCOUNT_REVIEW_PENDING')
        ->toMatch('/dormant review.{0,300}post|post.{0,300}dormant review/is')
        ->toMatch('/tier[ -]?1.{0,300}(keep|still|can).{0,100}post/is');
});

it('states in spec §5.2 that a stamped tier-2 or dormant-review account cannot post a new task', function () {
    expect(phase10Section(phase10Doc('docs/spec.md'), '### 5.2 Post a task'))
        ->toContain('ACCOUNT_REVIEW_PENDING')
        ->toMatch('/re-?verif/i');
});

it('states the ID image purge with its setting and the console answer in spec §5', function () {
    expect(phase10Section(phase10Doc('docs/spec.md'), '## 5. Functional requirements'))
        ->toContain('timers.id_image_purge_days')
        ->toMatch('/90 days/')
        ->toContain('Image deleted.');
});

it('gives PurgeIdImages its 03:00 Manila time and setting in the spec §8 job table', function () {
    $row = collect(explode("\n", phase10Section(phase10Doc('docs/spec.md'), '## 8. Architecture and tech stack')))
        ->first(fn (string $line) => str_starts_with($line, '| `PurgeIdImages`'));

    expect($row)->not->toBeNull()
        ->and($row)->toContain('03:00')->toContain('timers.id_image_purge_days');
});

it('lists webhooks:prune at 04:00 Manila in the spec §8 job table', function () {
    $row = collect(explode("\n", phase10Section(phase10Doc('docs/spec.md'), '## 8. Architecture and tech stack')))
        ->first(fn (string $line) => str_contains($line, 'webhooks:prune'));

    expect($row)->not->toBeNull()
        ->and($row)->toContain('04:00');
});

it('describes monitoring as built in spec §8: Sentry errors scrubbed, Pulse and Horizon behind the console sign-in', function () {
    $row = collect(explode("\n", phase10Section(phase10Doc('docs/spec.md'), '## 8. Architecture and tech stack')))
        ->first(fn (string $line) => str_starts_with($line, '| Monitoring'));

    expect($row)->not->toBeNull()
        ->and($row)->toContain('/pulse')->toContain('/horizon')
        ->toMatch('/scrub/i')
        ->toMatch('/sign-?in|admin auth/i')
        ->toContain('PULSE_ENABLED');
});

it('describes backups as built in spec §8: app-level, encrypted, 01:30 Manila, needing the bucket and the maintenance account', function () {
    $section = phase10Section(phase10Doc('docs/spec.md'), '## 8. Architecture and tech stack');

    expect($section)->toContain('spatie/laravel-backup')
        ->toContain('01:30')
        ->toContain('AES-256')
        ->toMatch('/BACKUP_DISK_BUCKET.{0,200}DB_MAINT_USERNAME|DB_MAINT_USERNAME.{0,200}BACKUP_DISK_BUCKET/s');
});

// --- database.md ------------------------------------------------------------------------------

it('documents payment_webhooks retention and the stub payload in database.md', function () {
    $section = phase10Section(phase10Doc('docs/database.md'), '### `payment_webhooks`');

    expect($section)->toContain('retention.invalid_webhook_days')
        ->toContain('retention.webhook_payload_days')
        ->toContain('{"pruned": true}')
        ->toContain('webhooks:prune')
        ->toMatch('/30 days/')
        ->toMatch('/180 days/');
});

it('documents the ID image purge on verifications in database.md', function () {
    $section = phase10Section(phase10Doc('docs/database.md'), '### `verifications`');

    expect($section)->toContain('PurgeIdImages')->toContain('timers.id_image_purge_days');
});

it('lists the Phase 10 settings with their defaults and bounds in database.md', function () {
    $section = phase10Section(phase10Doc('docs/database.md'), '### `settings`');

    expect($section)->toContain('"id_image_purge_days":90')
        ->toContain('"invalid_webhook_days":30')
        ->toContain('"webhook_payload_days":180')
        ->toContain('`retention`')
        ->toMatch('/30.{1,3}365/')
        ->toMatch('/7.{1,3}365/')
        ->toMatch('/90.{1,3}730/');
});

it('lists the pulse_* tables in database.md', function () {
    expect(phase10Doc('docs/database.md'))->toContain('pulse_entries')->toContain('pulse_aggregates')->toContain('pulse_values');
});

it('documents the maintenance account and its grants in database.md', function () {
    expect(phase10Doc('docs/database.md'))
        ->toContain('db:grants --role=maintenance')
        ->toContain('mysql_maintenance')
        ->toContain('LOCK TABLES')
        ->toContain('UPDATE (payload)')
        ->toMatch('/app.{0,80}no `?DELETE`? on `?payment_webhooks/is');
});

// --- docs/ops.md ------------------------------------------------------------------------------

it('documents Sentry and Pulse switches in docs/ops.md', function () {
    expect(phase10Doc('docs/ops.md'))
        ->toContain('SENTRY_LARAVEL_DSN')
        ->toContain('PULSE_ENABLED=false')
        ->toMatch('/Pulse.{0,200}on unless|on unless.{0,200}PULSE_ENABLED/is');
});

it('documents publishing the API docs in docs/ops.md', function () {
    expect(phase10Doc('docs/ops.md'))->toContain('php artisan docs:publish')->toContain('docs/api/');
});

it('documents who opens Horizon and Pulse in docs/ops.md', function () {
    expect(phase10Doc('docs/ops.md'))->toContain('ops.view')->toContain('ops.manage');
});

// --- BUILD_PLAN.md ----------------------------------------------------------------------------

it('adds an "as built" note for 10a to the Phase 10 section of BUILD_PLAN', function () {
    $section = phase10Section(phase10Doc('docs/BUILD_PLAN.md'), '## Phase 10');

    expect($section)->toMatch('/as built,\s*10a/i');

    $note = substr($section, (int) stripos($section, 'As built, 10a'));

    foreach (['PurgeIdImages', 'webhooks:prune', 'spatie/laravel-backup', 'Horizon', 'Pulse', 'Sentry'] as $word) {
        expect($note)->toContain($word);
    }
});

it('adds an "as built" note for 10b to the Phase 10 section of BUILD_PLAN', function () {
    $section = phase10Section(phase10Doc('docs/BUILD_PLAN.md'), '## Phase 10');

    expect($section)->toMatch('/as built,\s*10b/i');

    $note = substr($section, (int) stripos($section, 'As built, 10b'));

    foreach (['ACCOUNT_REVIEW_PENDING', 'docs/api', 'PrivacySweepTest', 'MoneySourceScanTest', 'admin-requests'] as $word) {
        expect($note)->toContain($word);
    }
});

it('adds closing an account with a balance to BUILD_PLAN as a post-launch item (Q12)', function () {
    expect(phase10Doc('docs/BUILD_PLAN.md'))->toMatch('/post-launch.{0,400}clos\w* .{0,40}balance|clos\w* .{0,40}balance.{0,400}post-launch/is');
});

// --- decision 0010 ----------------------------------------------------------------------------

it('records the O8 build and the docs publishing command in decision 0010', function () {
    expect(phase10Doc('docs/decisions/0010-phase-10-hardening.md'))
        ->toContain('ACCOUNT_REVIEW_PENDING')
        ->toContain('post_blocked_reason')
        ->toContain('docs:publish');
});

<?php

/*
| Doc checks for plan tasks 14 (Q21, edit directly) and 15 (Q23, the Phase 6
| leftovers). Decision records keep their history and are only checked for
| the decisions they must record.
*/

function phase7Doc(string $path): string
{
    return (string) file_get_contents(base_path($path));
}

/**
 * The text of a markdown section from its heading up to the next heading of the same or higher level.
 */
function phase7Section(string $doc, string $heading): string
{
    $start = strpos($doc, $heading);
    expect($start)->not->toBeFalse("Section [{$heading}] is missing");
    $level = strspn($heading, '#');
    $rest = substr($doc, (int) $start + strlen($heading));
    $end = preg_match('/\n#{1,'.$level.'} /', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($rest);

    return substr($rest, 0, $end);
}

it('documents the Phase 7 columns and indexes in database.md', function () {
    $database = phase7Doc('docs/database.md');

    expect($database)->toContain('cancel_requested_by')
        ->toContain('cancel_requested_at')
        ->toContain('ratings_visible_task_index')
        ->toContain('reports_target_index');
    expect(phase7Section($database, '### `ratings`'))->toContain('`ulid`');
    expect(phase7Section($database, '### `dispute_evidence`'))->toContain('`ulid`');
});

it('documents the Phase 7 settings with their values in database.md', function () {
    $database = phase7Doc('docs/database.md');

    expect($database)->toContain('"rating_window_days":14')
        ->toContain('"rating_reveal_days":7')
        ->toContain('"dispute_response_hours":24')
        ->toContain('"no_start_hours":48')
        ->toContain('"max_dispute_photos":4')
        ->toContain('"report_hide_count":3');
});

it('lists cancel_requested among the notification kinds in database.md', function () {
    expect(phase7Doc('docs/database.md'))->toMatch('/Values of `kind`:[^\n]*`cancel_requested`/');
});

it('documents how the dispute statuses move and what poster_rated means in database.md', function () {
    $database = phase7Doc('docs/database.md');

    expect(phase7Section($database, '### `disputes`'))->toContain('awaiting_response')->toContain('dispute_response_hours');
    expect($database)->toMatch('/\| `poster_rated` \/ `worker_rated` \| BOOLEAN \|[^|\n]*\| [^|\n]*(given|has rated)[^\n]*\|/i');
});

it('states the 14-day rating window and the reveal rule in spec section 5.7', function () {
    $ratings = phase7Section(phase7Doc('docs/spec.md'), '### 5.7 Ratings');

    expect($ratings)->toContain('14')
        ->toContain('rating_window_days')
        ->toContain('rating_reveal_days')
        ->toContain('7 days');
});

it('names the Phase 7 timers and limits in the spec', function () {
    expect(phase7Doc('docs/spec.md'))->toContain('no_start_hours')
        ->toContain('dispute_response_hours')
        ->toContain('max_dispute_photos')
        ->toContain('report_hide_count');
});

it('records the Phase 7 decisions in decision 0007', function () {
    $files = glob(base_path('docs/decisions/0007-*.md')) ?: [];
    expect($files)->toHaveCount(1);
    $decision = (string) file_get_contents($files[0]);

    expect($decision)->toContain('Q1')
        ->toContain('Q23')
        ->toContain('cancel_requested')
        ->toContain('rating_window_days')
        ->toContain('report_hide_count')
        ->toMatch('/lock order/i');
});

// --- task 15: Phase 6 leftovers (Q23) ------------------------------------------------

it('names Cebuano, not Tausug, as the third keyword language in the spec', function () {
    $spec = phase7Doc('docs/spec.md');

    expect($spec)->not->toContain('Tausug')
        ->toContain('Cebuano');
});

it('lists the moderation word languages as en, fil and ceb in database.md', function () {
    $database = phase7Doc('docs/database.md');

    expect($database)->not->toContain('`tsg`')
        ->toMatch('/\| `language` \| VARCHAR\(8\) \| \| `en`, `fil`, `ceb` \|/');
});

it('uses a neutral landmark example, not the mosque, in the spec and database.md (:dataset)', function (string $path) {
    expect(phase7Doc($path))->not->toContain('beside the mosque')
        ->not->toContain('Beside the mosque');
})->with(['docs/spec.md', 'docs/database.md']);

it('names Vue 3 and Inertia, never Filament, for the admin console (:dataset)', function (string $path) {
    expect(phase7Doc($path))->not->toContain('Filament');
})->with(['docs/spec.md', 'docs/database.md', 'docs/BUILD_PLAN.md']);

it('says Vue 3 and Inertia for the admin console in the spec', function () {
    expect(phase7Doc('docs/spec.md'))->toContain('Inertia')->toContain('Vue 3');
});

it('gives the Phase 5 applicant cap as 15 in the build plan (decision 0005)', function () {
    $plan = phase7Doc('docs/BUILD_PLAN.md');

    expect($plan)->not->toContain('cap 30')
        ->toContain('cap 15');
});

<?php

/*
| Doc checks for the edits the owner asked for on 2026-10-28 (plan task 1,
| and task 9 for the band in the feed sample).
*/

function doc(string $path): string
{
    return (string) file_get_contents(base_path($path));
}

it('says up to 15 applicants per task in the spec, not 30', function () {
    expect(doc('docs/spec.md'))->toContain('Up to 15 applicants per task')
        ->not->toContain('Up to 30 applicants');
});

it('notes the cap of 15 in database.md', function () {
    $database = doc('docs/database.md');

    expect($database)->toContain('max 15')
        ->not->toContain('max 30');
});

it('lists max_applicants 15 as the settings starting value in database.md', function () {
    expect(doc('docs/database.md'))->toMatch('/max_applicants[^\n]{0,40}\b15\b/');
});

it('replaces the outdated feed sample in database.md with the real TaskFeedQuery SQL', function () {
    $database = doc('docs/database.md');

    expect($database)->not->toContain('ST_Buffer')
        ->not->toContain('ST_SRID(POINT')
        ->toContain('TaskFeedQuery')
        ->toContain("'axis-order=long-lat'")
        ->toContain('MBRContains')
        ->toContain('ST_Distance_Sphere')
        ->toContain('HAVING distance_m <= :radius_m')
        ->toContain('6371008.8');
});

it('orders the database.md feed sample by the standing band first', function () {
    expect(doc('docs/database.md'))->toContain('ORDER BY t.standing_band DESC');
});

it('no longer lists the feed sample as a spec change the owner still applies in decision 0004', function () {
    expect(doc('docs/decisions/0004-phase-4-tasks.md'))->not->toContain('database.md feed sample');
});

it('records decision 0005 with the cap, the standing rules and the owner doc edits', function () {
    $path = base_path('docs/decisions/0005-phase-5-applications.md');

    expect(file_exists($path))->toBeTrue('docs/decisions/0005-phase-5-applications.md is missing');

    $decision = (string) file_get_contents($path);
    expect($decision)->toContain('15')
        ->toContain('standing')
        ->toContain('StandingService::reward()')
        ->toContain('standing_band')
        ->toContain('worker_dropout')
        ->toContain('max_application_photos');
});

<?php

it('stores application time in UTC', function () {
    expect(config('app.timezone'))->toBe('UTC');
});

it('displays times in Asia/Manila', function () {
    expect(config('app.display_timezone'))->toBe('Asia/Manila');
});

it('loads the Bayanihan Scribe config when Scribe is installed', function () {
    expect(config('scribe.title'))->toBe('Bayanihan API')
        ->and(config('scribe.routes.0.match.prefixes'))->toContain('api/v1/*');
});

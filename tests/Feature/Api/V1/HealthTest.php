<?php

use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

it('returns 200 with status ok', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertJsonPath('data.status', 'ok');
});

it('returns the current time as ISO 8601 UTC with a Z suffix', function () {
    $this->travelTo(Carbon::parse('2026-10-23 03:00:00', 'UTC'));

    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok', 'time' => '2026-10-23T03:00:00Z']]);
});

it('does not depend on the Accept header', function () {
    $this->get('/api/v1/health', ['Accept' => 'text/html'])
        ->assertOk()
        ->assertJsonPath('data.status', 'ok');
});

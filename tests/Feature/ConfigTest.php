<?php

it('stores application time in UTC', function () {
    expect(config('app.timezone'))->toBe('UTC');
});

it('displays times in Asia/Manila', function () {
    expect(config('app.display_timezone'))->toBe('Asia/Manila');
});

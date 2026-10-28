<?php

use App\Services\StandingService;

it('puts standing :standing in band :band', function (int $standing, int $band) {
    expect(StandingService::band($standing))->toBe($band);
})->with([
    'floor' => [0, 0],
    'top of the low band' => [49, 0],
    'bottom of the fair band' => [50, 1],
    'top of the fair band' => [79, 1],
    'bottom of the good band' => [80, 2],
    'a new user' => [100, 2],
]);

it('names the thresholds and steps as constants', function () {
    expect(StandingService::MAX)->toBe(100)
        ->and(StandingService::PENALTY)->toBe(10)
        ->and(StandingService::REWARD)->toBe(2)
        ->and(StandingService::BAND_GOOD_MIN)->toBe(80)
        ->and(StandingService::BAND_FAIR_MIN)->toBe(50)
        ->and([StandingService::BAND_GOOD, StandingService::BAND_FAIR, StandingService::BAND_LOW])->toBe([2, 1, 0]);
});

it('ranks a higher band first, so bands sort descending', function () {
    expect(StandingService::band(100))->toBeGreaterThan(StandingService::band(70))
        ->and(StandingService::band(70))->toBeGreaterThan(StandingService::band(30));
});

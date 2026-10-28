<?php

use App\Services\MatchScore;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/*
| now = 2026-10-28T00:00Z, deadline = now + 3 days, as in the worked example of
| design/phase-5-plan.html section 6. Every expected value is worked out by hand:
| score = round(40 r + 25 c + 20 d + 15 e).
*/

function scoreNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-10-28T00:00:00Z');
}

function score(?string $ratingAvg, int $ratingCount, int $tasksDone, int $categoryDone, ?int $distanceM, ?CarbonInterface $start = null, ?CarbonInterface $deadline = null): int
{
    $now = scoreNow();

    return MatchScore::compute($ratingAvg, $ratingCount, $tasksDone, $categoryDone, $distanceM, $start ?? $now, $deadline ?? $now->addDays(3), $now);
}

it('scores Ben, 4.8 stars from 12 ratings, 21 jobs, 3 in the category, 0.6 km, can start now, as 87', function () {
    expect(score('4.8', 12, 21, 3, 600))->toBe(87);
});

it('scores Dodong, 4.2 stars from 5 ratings, 9 jobs, none in the category, 4.2 km, tomorrow, as 55', function () {
    expect(score('4.2', 5, 9, 0, 4200, scoreNow()->addDay()))->toBe(55);
});

it('scores Ella, 3.9 stars from 8 ratings, 10 jobs, 1 in the category, no location, in 2 days, as 41', function () {
    expect(score('3.9', 8, 10, 1, null, scoreNow()->addDays(2)))->toBe(41);
});

it('gives a worker with no ratings and no jobs the starter score 50 whatever else is sent', function (int $category, ?int $distance, int $startsInHours) {
    expect(score(null, 0, 0, $category, $distance, scoreNow()->addHours($startsInHours)))->toBe(MatchScore::STARTER)
        ->and(MatchScore::STARTER)->toBe(50);
})->with([
    'nearby and now' => [0, 0, 0],
    'far and late' => [5, 25000, 70],
    'no location' => [0, null, 1],
]);

it('treats a worker with no ratings but 2 jobs done as a neutral 0.5 rating, scoring 55 at 0 m starting now', function () {
    expect(score('0.0', 0, 2, 0, 0))->toBe(55);
});

it('counts a category history of 50 as 5, the cap', function () {
    expect(score('4.0', 4, 8, 50, 100))->toBe(score('4.0', 4, 8, 5, 100))
        ->and(score('4.0', 4, 8, 5, 100))->toBeGreaterThan(score('4.0', 4, 8, 4, 100))
        ->and(MatchScore::CATEGORY_CAP)->toBe(5);
});

it('gives the distance part 0 at 10 km and at 25 km, the same as no location', function (int $meters) {
    expect(score('4.8', 12, 21, 3, $meters))->toBe(score('4.8', 12, 21, 3, null))
        ->and(MatchScore::DISTANCE_ZERO_M)->toBe(10000);
})->with([10000, 25000]);

it('scores a start at or after the deadline 15 points lower than starting now', function () {
    $now = scoreNow();

    expect(score('4.8', 12, 21, 3, 600, $now->addDays(3)))->toBe(72)
        ->and(score('4.8', 12, 21, 3, 600, $now->addDays(5)))->toBe(72);
});

it('counts a start before now as now', function () {
    expect(score('4.8', 12, 21, 3, 600, scoreNow()->subDay()))->toBe(87);
});

it('gives the start part 0 when the deadline has already passed', function () {
    $now = scoreNow();

    expect(score('4.8', 12, 21, 3, 600, $now, $now->subHour()))->toBe(72);
});

it('scores a perfect worker 100 and the worst rated one 0', function () {
    expect(score('5.0', 5, 30, 5, 0))->toBe(100)
        ->and(score('0.0', 1, 1, 0, null, scoreNow()->addDays(3)))->toBe(0);
});

it('always returns an integer from 0 to 100', function () {
    mt_srand(5);

    foreach (range(1, 300) as $i) {
        $count = mt_rand(0, 40);
        $value = MatchScore::compute(
            $count === 0 && mt_rand(0, 1) === 0 ? null : number_format(mt_rand(0, 50) / 10, 1),
            $count,
            mt_rand(0, 60),
            mt_rand(0, 80),
            mt_rand(0, 1) === 0 ? null : mt_rand(0, 40000),
            scoreNow()->addMinutes(mt_rand(-5000, 9000)),
            scoreNow()->addMinutes(mt_rand(-2000, 9000)),
            scoreNow(),
        );

        expect($value)->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
    }
});

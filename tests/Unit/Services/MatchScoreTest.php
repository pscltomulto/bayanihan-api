<?php

use App\Services\MatchScore;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/*
| now = 2026-10-28T00:00Z, deadline = now + 3 days. Owner decision 2026-10-29:
| distance is no longer part of the score, so the other weights are rescaled to
| keep 0-100: score = round(50 r + 31 c + 19 e). Every expected value is worked
| out by hand.
*/

function scoreNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-10-28T00:00:00Z');
}

function score(?string $ratingAvg, int $ratingCount, int $tasksDone, int $categoryDone, ?CarbonInterface $start = null, ?CarbonInterface $deadline = null): int
{
    $now = scoreNow();

    return MatchScore::compute($ratingAvg, $ratingCount, $tasksDone, $categoryDone, $start ?? $now, $deadline ?? $now->addDays(3), $now);
}

it('weighs rating 50, category 31 and start time 19', function () {
    expect([MatchScore::RATING_WEIGHT, MatchScore::CATEGORY_WEIGHT, MatchScore::START_WEIGHT])->toBe([50, 31, 19])
        ->and(MatchScore::RATING_WEIGHT + MatchScore::CATEGORY_WEIGHT + MatchScore::START_WEIGHT)->toBe(100);
});

it('scores Ben, 4.8 stars from 12 ratings, 21 jobs, 3 in the category, can start now, as 86', function () {
    // 48 + 18.6 + 19 = 85.6
    expect(score('4.8', 12, 21, 3))->toBe(86);
});

it('scores Dodong, 4.2 stars from 5 ratings, 9 jobs, none in the category, tomorrow, as 55', function () {
    // 42 + 0 + 12.67 = 54.67
    expect(score('4.2', 5, 9, 0, scoreNow()->addDay()))->toBe(55);
});

it('scores Ella, 3.9 stars from 8 ratings, 10 jobs, 1 in the category, in 2 days, as 52', function () {
    // 39 + 6.2 + 6.33 = 51.53
    expect(score('3.9', 8, 10, 1, scoreNow()->addDays(2)))->toBe(52);
});

it('gives a worker with no ratings and no jobs the starter score 50 whatever else is sent', function (int $category, int $startsInHours) {
    expect(score(null, 0, 0, $category, scoreNow()->addHours($startsInHours)))->toBe(MatchScore::STARTER)
        ->and(MatchScore::STARTER)->toBe(50);
})->with([
    'now' => [0, 0],
    'late with history in the category' => [5, 70],
    'soon' => [0, 1],
]);

it('treats a worker with no ratings but 2 jobs done as a neutral 0.5 rating, scoring 44 starting now', function () {
    // 25 + 0 + 19
    expect(score('0.0', 0, 2, 0))->toBe(44);
});

it('counts a category history of 50 as 5, the cap', function () {
    expect(score('4.0', 4, 8, 50))->toBe(score('4.0', 4, 8, 5))
        ->and(score('4.0', 4, 8, 5))->toBeGreaterThan(score('4.0', 4, 8, 4))
        ->and(MatchScore::CATEGORY_CAP)->toBe(5);
});

it('scores a start at or after the deadline 19 points lower than starting now', function () {
    $now = scoreNow();

    // 48 + 18.6 = 66.6
    expect(score('4.8', 12, 21, 3, $now->addDays(3)))->toBe(67)
        ->and(score('4.8', 12, 21, 3, $now->addDays(5)))->toBe(67);
});

it('counts a start before now as now', function () {
    expect(score('4.8', 12, 21, 3, scoreNow()->subDay()))->toBe(86);
});

it('gives the start part 0 when the deadline has already passed', function () {
    $now = scoreNow();

    expect(score('4.8', 12, 21, 3, $now, $now->subHour()))->toBe(67);
});

it('scores a perfect worker 100 and the worst rated one 0', function () {
    expect(score('5.0', 5, 30, 5))->toBe(100)
        ->and(score('0.0', 1, 1, 0, scoreNow()->addDays(3)))->toBe(0);
});

it('takes no distance at all', function () {
    $parameters = array_map(fn (ReflectionParameter $p) => $p->getName(), (new ReflectionMethod(MatchScore::class, 'compute'))->getParameters());

    expect($parameters)->toBe(['ratingAvg', 'ratingCount', 'tasksDone', 'categoryDone', 'earliestStart', 'deadline', 'now'])
        ->and(defined(MatchScore::class.'::DISTANCE_ZERO_M'))->toBeFalse();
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
            scoreNow()->addMinutes(mt_rand(-5000, 9000)),
            scoreNow()->addMinutes(mt_rand(-2000, 9000)),
            scoreNow(),
        );

        expect($value)->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
    }
});

<?php

namespace App\Services;

use Carbon\CarbonInterface;

class MatchScore
{
    public const STARTER = 50;

    public const CATEGORY_CAP = 5;

    public const DISTANCE_ZERO_M = 10_000;

    public const RATING_WEIGHT = 40;

    public const CATEGORY_WEIGHT = 25;

    public const DISTANCE_WEIGHT = 20;

    public const START_WEIGHT = 15;

    private const NEUTRAL_RATING = 0.5;

    public static function compute(
        ?string $ratingAvg,
        int $ratingCount,
        int $tasksDone,
        int $categoryDone,
        ?int $distanceM,
        CarbonInterface $earliestStart,
        CarbonInterface $deadline,
        CarbonInterface $now,
    ): int {
        if ($ratingCount === 0 && $tasksDone === 0) {
            return self::STARTER;
        }

        $rating = $ratingCount > 0 ? (float) $ratingAvg / 5 : self::NEUTRAL_RATING;
        $category = min(max($categoryDone, 0), self::CATEGORY_CAP) / self::CATEGORY_CAP;
        $distance = $distanceM === null ? 0.0 : max(0.0, 1 - $distanceM / self::DISTANCE_ZERO_M);

        $window = $deadline->getTimestamp() - $now->getTimestamp();
        $lead = max(0, $earliestStart->getTimestamp() - $now->getTimestamp());
        $start = $window <= 0 ? 0.0 : max(0.0, 1 - $lead / $window);

        $score = (int) round(
            self::RATING_WEIGHT * $rating
            + self::CATEGORY_WEIGHT * $category
            + self::DISTANCE_WEIGHT * $distance
            + self::START_WEIGHT * $start
        );

        return max(0, min(100, $score));
    }
}

<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * Orders the applicant list; never shown to anyone. Distance is not part of
 * it (owner, 2026-10-29): the phone's location is the client's word.
 */
class MatchScore
{
    public const STARTER = 50;

    public const CATEGORY_CAP = 5;

    public const RATING_WEIGHT = 50;

    public const CATEGORY_WEIGHT = 31;

    public const START_WEIGHT = 19;

    private const NEUTRAL_RATING = 0.5;

    public static function compute(
        ?string $ratingAvg,
        int $ratingCount,
        int $tasksDone,
        int $categoryDone,
        CarbonInterface $earliestStart,
        CarbonInterface $deadline,
        CarbonInterface $now,
    ): int {
        if ($ratingCount === 0 && $tasksDone === 0) {
            return self::STARTER;
        }

        $rating = $ratingCount > 0 ? (float) $ratingAvg / 5 : self::NEUTRAL_RATING;
        $category = min(max($categoryDone, 0), self::CATEGORY_CAP) / self::CATEGORY_CAP;

        $window = $deadline->getTimestamp() - $now->getTimestamp();
        $lead = max(0, $earliestStart->getTimestamp() - $now->getTimestamp());
        $start = $window <= 0 ? 0.0 : max(0.0, 1 - $lead / $window);

        $score = (int) round(
            self::RATING_WEIGHT * $rating
            + self::CATEGORY_WEIGHT * $category
            + self::START_WEIGHT * $start
        );

        return max(0, min(100, $score));
    }
}

<?php

namespace App\Support;

/**
 * The poster sees how far an applicant was only as a band (owner,
 * 2026-10-29), so exact distances from several tasks can't be combined to
 * place the applicant.
 */
final class DistanceBand
{
    /** Upper bound in metres (exclusive) => band. */
    private const BANDS = [
        1_000 => 'under_1_km',
        3_000 => '1_3_km',
        5_000 => '3_5_km',
    ];

    public const OVER = 'over_5_km';

    /** Nearest band first, no distance last; ties fall to the caller's next keys. */
    public const ORDER_SQL = 'CASE WHEN applications.distance_m IS NULL THEN 4 WHEN applications.distance_m < 1000 THEN 0 WHEN applications.distance_m < 3000 THEN 1 WHEN applications.distance_m < 5000 THEN 2 ELSE 3 END';

    public static function of(?int $meters): ?string
    {
        if ($meters === null) {
            return null;
        }

        foreach (self::BANDS as $limit => $band) {
            if ($meters < $limit) {
                return $band;
            }
        }

        return self::OVER;
    }
}

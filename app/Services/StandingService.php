<?php

namespace App\Services;

class StandingService
{
    public const MAX = 100;

    public const PENALTY = 10;

    public const REWARD = 2;

    public const BAND_GOOD_MIN = 80;

    public const BAND_FAIR_MIN = 50;

    public const BAND_GOOD = 2;

    public const BAND_FAIR = 1;

    public const BAND_LOW = 0;

    public static function band(int $standing): int
    {
        return match (true) {
            $standing >= self::BAND_GOOD_MIN => self::BAND_GOOD,
            $standing >= self::BAND_FAIR_MIN => self::BAND_FAIR,
            default => self::BAND_LOW,
        };
    }
}

<?php

namespace App\Services;

use App\Support\Settings;
use LogicException;

/**
 * The one place fees are computed. Integers only; values come from the
 * `fees` setting (rate_percent 0..100, min >= 0, cash_out_fee >= 0).
 */
class FeeCalculator
{
    /**
     * Platform fee for a task: max(intdiv(points * rate_percent, 100), min).
     */
    public function taskFee(int $points): int
    {
        return max(intdiv($points * $this->setting('rate_percent'), 100), $this->setting('min'));
    }

    /**
     * Fee on the worker's share of a dispute split, capped at the share so the
     * worker never goes negative: min(share, max(intdiv(share * rate_percent, 100), min)).
     */
    public function splitFee(int $share): int
    {
        return min($share, $this->taskFee($share));
    }

    public function cashOutFee(): int
    {
        return $this->setting('cash_out_fee');
    }

    private function setting(string $name): int
    {
        $value = Settings::get("fees.{$name}");

        if (! is_int($value) || $value < 0 || ($name === 'rate_percent' && $value > 100)) {
            throw new LogicException("The fees.{$name} setting is missing or out of range.");
        }

        return $value;
    }
}

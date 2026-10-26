<?php

namespace App\Exceptions\Domain;

/**
 * The offer is above the poster's tier maximum (limits.tier1_max_task / tier2_max_task).
 */
class PointsOverTierLimit extends DomainException
{
    public function __construct(public readonly int $max, ?string $message = null)
    {
        parent::__construct($message ?? 'Your account tier can offer up to '.number_format($max).' points.');
    }

    public function errorCode(): string
    {
        return 'POINTS_OVER_TIER_LIMIT';
    }

    public function status(): int
    {
        return 422;
    }

    public function errors(): array
    {
        return ['points' => [$this->getMessage()], 'max' => $this->max];
    }
}

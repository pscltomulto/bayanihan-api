<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

final readonly class Checkout
{
    public function __construct(
        public string $ref,
        public string $url,
        public int $amountChargedCentavos,
        public CarbonImmutable $expiresAt,
    ) {}
}

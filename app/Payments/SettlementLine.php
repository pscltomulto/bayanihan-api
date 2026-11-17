<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

/**
 * One money movement the provider settled: kind cash_in (a paid checkout,
 * ref = cash_ins.provider_ref) or payout (ref = cash_outs.provider_ref).
 */
final readonly class SettlementLine
{
    public const KINDS = ['cash_in', 'payout'];

    public function __construct(
        public string $ref,
        public string $kind,
        public int $grossCentavos,
        public int $feeCentavos,
        public int $netCentavos,
        public CarbonImmutable $settledAt,
    ) {}
}

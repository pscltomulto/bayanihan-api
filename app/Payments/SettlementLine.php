<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

/**
 * One money movement the provider settled: kind cash_in (a paid checkout,
 * ref = cash_ins.provider_ref) or payout (ref = cash_outs.provider_ref).
 *
 * @phpstan-type SettlementLineArray array{ref: string, kind: string, gross_centavos: int, fee_centavos: int, net_centavos: int, settled_at: string}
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

    /**
     * Plain data only: the cache stores refuse to unserialize objects (cache.serializable_classes is false).
     *
     * @return SettlementLineArray
     */
    public function toArray(): array
    {
        return [
            'ref' => $this->ref,
            'kind' => $this->kind,
            'gross_centavos' => $this->grossCentavos,
            'fee_centavos' => $this->feeCentavos,
            'net_centavos' => $this->netCentavos,
            'settled_at' => $this->settledAt->toIso8601ZuluString('microsecond'),
        ];
    }

    /**
     * @param  SettlementLineArray  $line
     */
    public static function fromArray(array $line): self
    {
        return new self($line['ref'], $line['kind'], $line['gross_centavos'], $line['fee_centavos'], $line['net_centavos'], CarbonImmutable::parse($line['settled_at'])->utc());
    }
}

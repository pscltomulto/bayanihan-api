<?php

namespace App\Payments;

/**
 * The provider's settlement report for one Manila day (decision 0009 Q12).
 */
final readonly class SettlementReport
{
    /**
     * @param  list<SettlementLine>  $lines
     */
    public function __construct(public array $lines) {}
}

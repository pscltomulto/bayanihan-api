<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

/**
 * A provider event in provider-neutral terms (decision 0009 Q2).
 */
final readonly class WebhookEvent
{
    public const TYPES = ['checkout.paid', 'checkout.failed', 'checkout.expired', 'payout.paid', 'payout.failed'];

    public const OTHER = 'other';

    public function __construct(
        public string $id,
        public string $type,
        public ?string $ref,
        public ?int $amountCentavos,
        public CarbonImmutable $occurredAt,
        public ?string $failureCode,
    ) {}
}

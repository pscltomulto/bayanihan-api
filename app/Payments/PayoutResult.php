<?php

namespace App\Payments;

/**
 * status: accepted (an event follows), paid, failed (definite) or unknown
 * (timeout or error: the payout may have gone out, so resend with the same key).
 */
final readonly class PayoutResult
{
    public function __construct(
        public string $status,
        public ?string $ref,
        public ?string $failureCode,
    ) {}
}

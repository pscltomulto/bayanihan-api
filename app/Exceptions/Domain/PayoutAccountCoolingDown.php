<?php

namespace App\Exceptions\Domain;

/**
 * A payout account added less than timers.payout_account_cooldown_hours ago
 * (decision 0009, Q9: recycled SIMs).
 */
class PayoutAccountCoolingDown extends DomainException
{
    public function __construct(public readonly string $availableAt, string $message = 'This payout account can be used for cash-outs a little later.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'PAYOUT_ACCOUNT_COOLING_DOWN';
    }

    public function errors(): array
    {
        return ['available_at' => $this->availableAt];
    }
}

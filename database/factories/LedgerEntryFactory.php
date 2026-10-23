<?php

namespace Database\Factories;

use App\Enums\LedgerBucket;
use App\Enums\LedgerType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A single ledger row for tests that need one to exist. It does not move the
 * wallet balance; real money events go through WalletService.
 *
 * @extends Factory<LedgerEntry>
 */
class LedgerEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $amount = fake()->numberBetween(50, 1000);

        return [
            'group_ulid' => (string) Str::ulid(),
            'wallet_user_id' => Wallet::factory(),
            'type' => LedgerType::CashIn,
            'bucket' => LedgerBucket::Available,
            'amount' => $amount,
            'balance_after' => $amount,
            'reason' => null,
            'idempotency_key' => 'factory:'.Str::ulid(),
        ];
    }
}

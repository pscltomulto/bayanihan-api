<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A zero-balance wallet. Balances only change through WalletService.
 *
 * @extends Factory<Wallet>
 */
class WalletFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->withoutWalletAndStats(),
            'available' => 0,
            'locked' => 0,
            'pending_cash_out' => 0,
            'lifetime_earned' => 0,
            'lifetime_cash_in' => 0,
            'cash_out_frozen' => false,
            'version' => 0,
        ];
    }
}

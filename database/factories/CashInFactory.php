<?php

namespace Database\Factories;

use App\Enums\CashInStatus;
use App\Enums\PaymentProvider;
use App\Enums\PayoutChannel;
use App\Models\CashIn;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashIn>
 */
class CashInFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $points = fake()->randomElement([50, 100, 200, 500, 1000]);

        return [
            'user_id' => User::factory(),
            'points' => $points,
            'amount_charged_centavos' => $points * 100,
            'provider' => PaymentProvider::Paymongo,
            'channel' => PayoutChannel::Gcash,
            'provider_ref' => null,
            'checkout_url' => null,
            'status' => CashInStatus::Pending,
            'paid_at' => null,
        ];
    }
}

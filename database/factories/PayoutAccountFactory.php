<?php

namespace Database\Factories;

use App\Enums\PayoutChannel;
use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayoutAccount>
 */
class PayoutAccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'channel' => fake()->randomElement(PayoutChannel::cases()),
            'account_number' => '09'.fake()->numerify('#########'),
            'account_name' => UserFactory::fullName(),
            'is_default' => fn (array $attributes) => ! PayoutAccount::query()->where('user_id', $attributes['user_id'])->where('is_default', true)->exists(),
        ];
    }
}

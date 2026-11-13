<?php

namespace Database\Factories;

use App\Enums\CashOutStatus;
use App\Enums\PaymentProvider;
use App\Enums\PayoutChannel;
use App\Models\CashOut;
use App\Models\PayoutAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A requested cash-out whose channel/account snapshot matches the user's payout account.
 *
 * @extends Factory<CashOut>
 */
class CashOutFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $points = fake()->randomElement([100, 200, 500, 1000]);
        $fee = 15;

        return [
            'user_id' => User::factory(),
            'channel' => PayoutChannel::Gcash,
            'account_number' => '09'.fake()->numerify('#########'),
            'account_name' => UserFactory::fullName(),
            'payout_account_id' => fn (array $attributes) => PayoutAccount::factory()->create([
                'user_id' => $attributes['user_id'],
                'channel' => $attributes['channel'],
                'account_number' => $attributes['account_number'],
                'account_name' => $attributes['account_name'],
            ])->id,
            'points' => $points,
            'fee' => $fee,
            'net_amount' => $points - $fee,
            'provider' => PaymentProvider::Fake,
            'provider_ref' => null,
            'status' => CashOutStatus::Requested,
            'failure_reason' => null,
            'retry_count' => 0,
            'paid_at' => null,
        ];
    }

    public function processing(): static
    {
        return $this->state(fn () => [
            'status' => CashOutStatus::Processing,
            'attempt' => 1,
            'attempted_at' => now(),
            'provider_ref' => 'payout_'.fake()->unique()->bothify('????????????'),
        ]);
    }

    public function unknownOutcome(): static
    {
        return $this->state(fn () => [
            'status' => CashOutStatus::Processing,
            'attempt' => 1,
            'attempted_at' => now(),
            'outcome_unknown' => true,
        ]);
    }

    public function paid(): static
    {
        return $this->processing()->state(fn () => ['status' => CashOutStatus::Paid, 'paid_at' => now()]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => CashOutStatus::Failed,
            'attempt' => 1,
            'attempted_at' => now(),
            'failed_at' => now(),
            'failure_reason' => 'account_invalid',
        ]);
    }

    public function held(string $reason = 'frozen'): static
    {
        return $this->state(fn () => ['status' => CashOutStatus::Held, 'held_reason' => $reason]);
    }
}

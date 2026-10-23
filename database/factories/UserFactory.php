<?php

namespace Database\Factories;

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\Barangay;
use App\Models\User;
use App\Models\UserStats;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;

/**
 * Creates a tier 0 Dumaguete user together with its zero wallet and user_stats row,
 * the same way sign-up will.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public const FIRST_NAMES = [
        'Juan', 'Maria', 'Jose', 'Ana', 'Mark', 'Kristine', 'John Paul', 'Mary Grace', 'Rodel', 'Jessa',
        'Arnel', 'Liezl', 'Rommel', 'Jocelyn', 'Ramil', 'Marites', 'Jun', 'Rhea', 'Noel', 'Cherry',
    ];

    public const LAST_NAMES = [
        'Dela Cruz', 'Santos', 'Reyes', 'Cruz', 'Bautista', 'Villanueva', 'Garcia', 'Mendoza', 'Ramos', 'Aquino',
        'Tan', 'Sy', 'Alcala', 'Bacalso', 'Cabahug', 'Dumdum', 'Enriquez', 'Futalan', 'Pacquiao', 'Teves',
    ];

    public static function fullName(): string
    {
        return fake()->randomElement(self::FIRST_NAMES).' '.fake()->randomElement(self::LAST_NAMES);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'phone' => '+639'.fake()->unique()->numerify('#########'),
            'phone_verified_at' => now(),
            'display_name' => fake()->randomElement(self::FIRST_NAMES),
            'barangay_id' => null,
            'bio' => null,
            'language' => Language::Fil,
            'tier' => Tier::PhoneVerified,
            'legal_name' => null,
            'birth_date' => null,
            'status' => UserStatus::Active,
            'last_active_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            $wallet = new Wallet;
            $wallet->user_id = $user->id;
            $wallet->save();

            $stats = new UserStats;
            $stats->user_id = $user->id;
            $stats->save();
        });
    }

    /**
     * Profile complete: display name and barangay set (tier 1).
     */
    public function tier1(): static
    {
        return $this->state(fn (array $attributes) => [
            'display_name' => $attributes['display_name'] ?? fake()->randomElement(self::FIRST_NAMES),
            'barangay_id' => Barangay::factory(),
            'tier' => Tier::ProfileComplete,
        ]);
    }

    /**
     * ID verified (tier 2): a tier 1 profile plus the legal name and birth date from the ID.
     */
    public function tier2(): static
    {
        return $this->tier1()->state([
            'tier' => Tier::IdVerified,
            'legal_name' => self::fullName(),
            'birth_date' => fake()->dateTimeBetween('-60 years', '-18 years')->format('Y-m-d'),
        ]);
    }

    /**
     * Skip the automatic wallet and user_stats rows (used by the Wallet and
     * UserStats factories). Call it before adding other afterCreating callbacks.
     */
    public function withoutWalletAndStats(): static
    {
        return $this->newInstance(['afterCreating' => new Collection]);
    }
}

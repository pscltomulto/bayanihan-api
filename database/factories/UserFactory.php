<?php

namespace Database\Factories;

use App\Enums\Language;
use App\Enums\Tier;
use App\Enums\UserStatus;
use App\Models\Barangay;
use App\Models\Consent;
use App\Models\User;
use App\Models\UserStats;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Creates a tier 0 Dumaguete user together with its zero wallet and user_stats row,
 * the same way sign-up will, who has accepted the current Terms and Privacy
 * notice (withoutConsent() for one who has not).
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    private bool $consented = true;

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
            app(WalletService::class)->openWallet($user);

            $stats = new UserStats;
            $stats->user_id = $user->id;
            $stats->save();
        });
    }

    /**
     * A user who has not accepted the current Terms and Privacy notice.
     */
    public function withoutConsent(): static
    {
        $factory = $this->newInstance();
        $factory->consented = false;

        return $factory;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function newInstance(array $arguments = []): static
    {
        $factory = parent::newInstance($arguments);
        $factory->consented = $this->consented;

        return $factory;
    }

    /**
     * The consent rows are added here rather than in configure(), whose
     * callbacks withoutWalletAndStats() drops and withoutConsent() cannot reach.
     *
     * @param  Collection<int, Model>  $instances
     */
    protected function callAfterCreating(Collection $instances, ?Model $parent = null): void
    {
        parent::callAfterCreating($instances, $parent);

        if (! $this->consented) {
            return;
        }

        $rows = [];

        foreach ($instances as $user) {
            foreach (['terms' => 'bayanihan.legal.terms_version', 'privacy' => 'bayanihan.legal.privacy_version'] as $kind => $version) {
                $rows[] = [
                    'user_id' => $user->getKey(), 'kind' => $kind, 'version' => (string) config($version),
                    'verification_id' => null, 'ip' => '127.0.0.1', 'user_agent' => 'factory', 'accepted_at' => now(),
                ];
            }
        }

        Consent::query()->insert($rows);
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

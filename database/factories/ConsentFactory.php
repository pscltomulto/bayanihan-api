<?php

namespace Database\Factories;

use App\Enums\ConsentKind;
use App\Models\Consent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An accepted current Terms row; tests choose another kind or version with state().
 *
 * @extends Factory<Consent>
 */
class ConsentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->withoutConsent(),
            'kind' => ConsentKind::Terms,
            'version' => (string) config('bayanihan.legal.terms_version'),
            'verification_id' => null,
            'ip' => '127.0.0.1',
            'user_agent' => 'Pest',
            'accepted_at' => now(),
        ];
    }
}

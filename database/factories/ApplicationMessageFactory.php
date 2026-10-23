<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\ApplicationMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A question from the applicant.
 *
 * @extends Factory<ApplicationMessage>
 */
class ApplicationMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'sender_id' => fn (array $attributes) => Application::query()->findOrFail($attributes['application_id'])->worker_id,
            'body' => fake()->randomElement(['May sariling gamit po ba kayo?', 'Ilang oras po ito?', 'Is parking available?']),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Application>
 */
class ApplicationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'worker_id' => User::factory(),
            'note' => fake()->randomElement(['Kaya ko po ito bukas ng umaga.', 'I live nearby in Piapi.', null]),
            'earliest_start_at' => now()->addHours(2),
            'distance_m' => fake()->numberBetween(100, 5000),
            'category_done' => 0,
            'match_score' => fake()->numberBetween(0, 100),
            'shortlisted' => false,
            'status' => ApplicationStatus::Pending,
        ];
    }
}

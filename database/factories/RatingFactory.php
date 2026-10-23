<?php

namespace Database\Factories;

use App\Enums\RatedRole;
use App\Models\Rating;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * On a completed task: the poster rating the worker; forPoster() flips it.
 *
 * @extends Factory<Rating>
 */
class RatingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory()->completed(),
            'from_user_id' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->poster_id,
            'to_user_id' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->worker_id,
            'role_of_rated' => RatedRole::Worker,
            'stars' => fake()->numberBetween(1, 5),
            'comment' => fake()->randomElement(['Maayos ang trabaho, salamat!', 'On time and friendly.', null]),
            'visible' => false,
        ];
    }

    /**
     * The worker rating the poster.
     */
    public function forPoster(): static
    {
        return $this->state([
            'from_user_id' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->worker_id,
            'to_user_id' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->poster_id,
            'role_of_rated' => RatedRole::Poster,
        ]);
    }
}

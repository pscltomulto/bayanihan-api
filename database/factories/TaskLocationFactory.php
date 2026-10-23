<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskLocation;
use Illuminate\Database\Eloquent\Factories\Factory;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * @extends Factory<TaskLocation>
 */
class TaskLocationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'location' => new Point(fake()->latitude(9.28, 9.34), fake()->longitude(123.28, 123.33), 4326),
            'landmark' => fake()->randomElement(['Near Silliman University gate', 'Beside the barangay hall', 'Across Lee Plaza', 'Behind the public market']),
            'address_text' => null,
            'hidden_at' => null,
        ];
    }
}

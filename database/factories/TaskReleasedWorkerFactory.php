<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskReleasedWorker>
 */
class TaskReleasedWorkerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'worker_id' => User::factory(),
            'reason' => 'Did not start before the deadline',
            'released_at' => now(),
        ];
    }
}

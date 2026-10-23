<?php

namespace Database\Factories;

use App\Enums\TaskPhotoKind;
use App\Models\Task;
use App\Models\TaskPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TaskPhoto>
 */
class TaskPhotoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'kind' => TaskPhotoKind::Task,
            'path' => 'tasks/'.Str::lower((string) Str::ulid()).'.jpg',
            'sort' => 0,
        ];
    }
}

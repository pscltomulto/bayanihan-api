<?php

namespace Database\Factories;

use App\Enums\DisputeReason;
use App\Enums\DisputeStatus;
use App\Models\Dispute;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open dispute raised by the task poster.
 *
 * @extends Factory<Dispute>
 */
class DisputeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'opened_by' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->poster_id,
            'reason' => DisputeReason::NotDone,
            'statement_poster' => 'Hindi natapos ang trabaho.',
            'status' => DisputeStatus::Open,
            'response_due_at' => now()->addHours(24),
            'decision_due_at' => now()->addHours(72),
        ];
    }
}

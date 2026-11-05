<?php

namespace Database\Factories;

use App\Enums\DisputeOutcome;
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

    public function awaitingResponse(): static
    {
        return $this->state(['status' => DisputeStatus::AwaitingResponse, 'statement_worker' => null]);
    }

    public function open(): static
    {
        return $this->state(['status' => DisputeStatus::Open, 'statement_worker' => 'Natapos ko ang trabaho.']);
    }

    public function resolved(): static
    {
        return $this->state([
            'status' => DisputeStatus::Resolved,
            'statement_worker' => 'Natapos ko ang trabaho.',
            'outcome' => DisputeOutcome::RefundPoster,
            'worker_share' => 0,
            'admin_note' => 'Refunded after review.',
            'resolved_at' => now(),
        ]);
    }
}

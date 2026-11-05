<?php

namespace Database\Factories;

use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\ChatMessage;
use App\Models\Rating;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open report against a user profile.
 *
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reporter_id' => User::factory(),
            'reported_user_id' => User::factory(),
            'reportable_type' => 'user',
            'reportable_id' => fn (array $attributes) => $attributes['reported_user_id'],
            'reason' => ReportReason::Spam,
            'details' => null,
            'status' => ReportStatus::Open,
            'action_taken' => null,
        ];
    }

    public function forTask(Task $task): static
    {
        return $this->state(['reportable_type' => 'task', 'reportable_id' => $task->id, 'reported_user_id' => $task->poster_id]);
    }

    public function forChatMessage(ChatMessage $message): static
    {
        return $this->state(['reportable_type' => 'chat_message', 'reportable_id' => $message->id, 'reported_user_id' => $message->sender_id]);
    }

    public function forRating(Rating $rating): static
    {
        return $this->state(['reportable_type' => 'rating', 'reportable_id' => $rating->id, 'reported_user_id' => $rating->from_user_id]);
    }
}

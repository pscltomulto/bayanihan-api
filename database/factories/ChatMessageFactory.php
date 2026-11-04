<?php

namespace Database\Factories;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A text message from the task poster, in the pairing with the task's current worker.
 *
 * @extends Factory<ChatMessage>
 */
class ChatMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'worker_id' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->worker_id ?? User::factory(),
            'sender_id' => fn (array $attributes) => Task::query()->findOrFail($attributes['task_id'])->poster_id,
            'type' => ChatMessageType::Text,
            'body' => fake()->randomElement(['Salamat po!', 'Andito na po ako sa gate.', 'See you at 9 AM.']),
            'image_path' => null,
            'flagged' => false,
        ];
    }
}

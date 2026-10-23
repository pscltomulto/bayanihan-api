<?php

namespace Database\Factories;

use App\Enums\AdminAction;
use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A note an admin left on a user.
 *
 * @extends Factory<AdminLog>
 */
class AdminLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'admin_user_id' => AdminUser::factory(),
            'role' => fn (array $attributes) => AdminUser::query()->findOrFail($attributes['admin_user_id'])->role,
            'action' => AdminAction::UserNote,
            'subject_type' => 'user',
            'subject_id' => User::factory(),
            'before' => null,
            'after' => null,
            'amount' => null,
            'reason' => 'Called the user to confirm the task details.',
            'approved_by' => null,
            'ip' => fake()->ipv4(),
        ];
    }
}

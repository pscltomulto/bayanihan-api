<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserStats;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserStats>
 */
class UserStatsFactory extends Factory
{
    protected $model = UserStats::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->withoutWalletAndStats(),
            'rating_avg' => 0,
            'rating_count' => 0,
            'rating_sum' => 0,
            'tasks_done' => 0,
            'tasks_posted' => 0,
            'tasks_cancelled' => 0,
            'dropouts' => 0,
            'disputes_opened' => 0,
            'disputes_lost' => 0,
            'reports_received' => 0,
            'last_completed_at' => null,
            'standing' => 100,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\User;
use App\Models\UserCategoryStat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserCategoryStat>
 */
class UserCategoryStatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $count = fake()->numberBetween(0, 20);

        return [
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'completed_count' => $count,
            'rating_count' => $count,
            'rating_sum' => $count * fake()->numberBetween(3, 5),
        ];
    }
}

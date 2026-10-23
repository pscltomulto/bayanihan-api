<?php

namespace Database\Factories;

use App\Enums\LocationSource;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * An open task in Dumaguete with no worker yet.
 *
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $points = fake()->randomElement([50, 100, 150, 200, 300, 500, 800, 1000]);

        return [
            'poster_id' => User::factory(),
            'worker_id' => null,
            'category_id' => Category::factory(),
            'barangay_id' => Barangay::factory(),
            'title' => fake()->randomElement([
                'Linis ng bahay bago mag-fiesta',
                'Laba ng 2 basket na damit',
                'Hugas ng kotse sa Rizal Boulevard',
                'Ayos ng tumutulong gripo',
                'Bili ng gamot sa Robinsons',
                'Tutor sa Math, Grade 5',
                'Putol ng damo sa bakuran',
            ]),
            'description' => fake()->sentence(14),
            'points' => $points,
            'fee' => max(intdiv($points * 5, 100), 10),
            'approx_location' => new Point(fake()->latitude(9.28, 9.34), fake()->longitude(123.28, 123.33), 4326),
            'location_source' => LocationSource::Gps,
            'checkin_flag' => false,
            'deadline_at' => now()->addDays(3),
            'status' => TaskStatus::Open,
            'moderation' => TaskModeration::Clean,
        ];
    }
}

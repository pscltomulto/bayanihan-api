<?php

namespace Database\Factories;

use App\Enums\ApplicationsClosedReason;
use App\Enums\CompletedBy;
use App\Enums\LocationSource;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * An open task in Dumaguete with no worker yet, posted by a tier 1 user in
 * the poster's barangay. withLocation() adds the exact pin; completed() a worker.
 * Escrow ledger rows are not created here (Phase 2 WalletService).
 *
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    private const METERS_PER_DEGREE = 111_320;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $points = fake()->randomElement([50, 100, 150, 200, 300, 500, 800, 1000]);

        return [
            'poster_id' => User::factory()->tier1(),
            'worker_id' => null,
            'category_id' => Category::factory(),
            'barangay_id' => fn (array $attributes) => User::query()->findOrFail($attributes['poster_id'])->barangay_id
                ?? Barangay::factory()->create()->id,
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
            'approx_anchor' => true,
            'location_source' => LocationSource::Gps,
            'checkin_flag' => false,
            'deadline_at' => now()->addDays(3),
            'status' => TaskStatus::Open,
            'moderation' => TaskModeration::Clean,
            'standing_band' => 2,
            'proof_photos_required' => true,
        ];
    }

    /**
     * Adds the private exact pin, 100-300 m from the public approx_location.
     */
    public function withLocation(): static
    {
        return $this->afterCreating(function (Task $task): void {
            $distance = fake()->numberBetween(100, 300);
            $bearing = deg2rad(fake()->numberBetween(0, 359));
            $lat = $task->approx_location->latitude;
            $lng = $task->approx_location->longitude;

            TaskLocation::factory()->create([
                'task_id' => $task->id,
                'location' => new Point(
                    $lat + $distance * cos($bearing) / self::METERS_PER_DEGREE,
                    $lng + $distance * sin($bearing) / (self::METERS_PER_DEGREE * cos(deg2rad($lat))),
                    4326,
                ),
            ]);
        });
    }

    /**
     * Completed by a tier 1 worker and confirmed by the poster.
     */
    public function completed(): static
    {
        return $this->state(fn () => [
            'worker_id' => User::factory()->tier1(),
            'status' => TaskStatus::Completed,
            'applications_open' => false,
            'applications_closed_reason' => ApplicationsClosedReason::Accepted,
            'accepted_at' => now()->subDays(2),
            'started_at' => now()->subDays(2)->addHour(),
            'proof_submitted_at' => now()->subDay(),
            'completed_at' => now()->subHours(12),
            'completed_by' => CompletedBy::Poster,
        ]);
    }
}

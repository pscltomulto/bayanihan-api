<?php

namespace Database\Factories;

use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\Report;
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
}

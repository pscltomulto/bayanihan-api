<?php

namespace Database\Factories;

use App\Models\Dispute;
use App\Models\DisputeEvidence;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DisputeEvidence>
 */
class DisputeEvidenceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dispute_id' => Dispute::factory(),
            'user_id' => fn (array $attributes) => Dispute::query()->findOrFail($attributes['dispute_id'])->opened_by,
            'path' => 'disputes/'.Str::lower((string) Str::ulid()).'.jpg',
        ];
    }
}

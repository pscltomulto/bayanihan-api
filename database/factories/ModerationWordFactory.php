<?php

namespace Database\Factories;

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use App\Models\ModerationWord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ModerationWord>
 */
class ModerationWordFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'word' => fake()->unique()->lexify('word-??????'),
            'language' => ModerationLanguage::Fil,
            'action' => ModerationAction::Review,
        ];
    }
}

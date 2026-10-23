<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\ApplicationPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ApplicationPhoto>
 */
class ApplicationPhotoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'path' => 'applications/'.Str::lower((string) Str::ulid()).'.jpg',
            'sort' => 0,
        ];
    }
}

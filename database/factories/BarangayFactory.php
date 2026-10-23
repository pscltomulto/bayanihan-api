<?php

namespace Database\Factories;

use App\Models\Barangay;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * A Dumaguete barangay with a unique key, so it never collides with seeded rows.
 *
 * @extends Factory<Barangay>
 */
class BarangayFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->randomElement(['Bantayan', 'Calindagan', 'Daro', 'Piapi', 'Taclobo', 'Looc', 'Bagacay', 'Talay']);

        return [
            'municipality' => 'dumaguete',
            'key' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 999999),
            'name' => $name,
            'center' => new Point(fake()->latitude(9.28, 9.34), fake()->longitude(123.28, 123.33), 4326),
            'radius_m' => 800,
            'active' => true,
        ];
    }
}

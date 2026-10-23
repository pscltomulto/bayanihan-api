<?php

namespace Database\Seeders;

use App\Models\Barangay;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The 30 barangays of Dumaguete City, all active (decision 0001 #3).
 * Inserts only the missing (municipality, key) rows and never overwrites name,
 * center, radius or active, so admin edits survive a re-seed. The centers are
 * placeholders: in production it refuses to fill an empty table, and warns
 * about every row it adds to a populated one.
 */
class BarangaySeeder extends Seeder
{
    private const MUNICIPALITY = 'dumaguete';

    private const CITY_CENTER_LAT = 9.3068;

    private const CITY_CENTER_LNG = 123.3054;

    private const NAMES = [
        'Bagacay', 'Bajumpandan', 'Balugo', 'Banilad', 'Bantayan', 'Batinguel', 'Bunao', 'Cadawinonan',
        'Calindagan', 'Camanjac', 'Candau-ay', 'Cantil-e', 'Daro', 'Junob', 'Looc', 'Mangnao-Canal', 'Motong',
        'Piapi', 'Poblacion 1', 'Poblacion 2', 'Poblacion 3', 'Poblacion 4', 'Poblacion 5', 'Poblacion 6',
        'Poblacion 7', 'Poblacion 8', 'Pulantubig', 'Tabuctubig', 'Taclobo', 'Talay',
    ];

    public function run(): void
    {
        $production = app()->isProduction();

        if ($production && ! Barangay::query()->exists()) {
            $this->command?->warn('Barangays not seeded: the centers are placeholders. Load surveyed barangays into production instead.');

            return;
        }

        // TODO(owner): replace placeholder centers with surveyed coordinates
        // Placeholder centers: a 6 x 5 grid, 0.012 degrees apart, around the city center.
        foreach (self::NAMES as $index => $name) {
            $key = Str::slug($name);

            if (Barangay::query()->where('municipality', self::MUNICIPALITY)->where('key', $key)->exists()) {
                continue;
            }

            Barangay::query()->create([
                'municipality' => self::MUNICIPALITY,
                'key' => $key,
                'name' => $name,
                'center' => new Point(
                    self::CITY_CENTER_LAT + (($index % 6) - 2.5) * 0.012,
                    self::CITY_CENTER_LNG + (intdiv($index, 6) - 2) * 0.012,
                    4326,
                ),
                'radius_m' => 800,
                'active' => true,
            ]);

            if ($production) {
                $this->command?->warn("Barangay {$name} added with a placeholder center; correct it in the admin console.");
            }
        }
    }
}

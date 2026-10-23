<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * The nine task categories. Inserts only missing keys and never overwrites
 * labels, icon, sort or active, so admin edits survive a re-seed.
 */
class CategorySeeder extends Seeder
{
    /**
     * key => [label_en, label_fil, icon]; the array order is the sort order.
     */
    private const CATEGORIES = [
        'house_cleaning' => ['House cleaning', 'Paglilinis ng bahay', 'cleaning_services'],
        'laundry' => ['Laundry', 'Paglalaba', 'local_laundry_service'],
        'gardening' => ['Gardening', 'Paghahalaman', 'yard'],
        'car_wash' => ['Car wash', 'Paghuhugas ng sasakyan', 'local_car_wash'],
        'plumbing' => ['Plumbing', 'Pagtutubero', 'plumbing'],
        'repairs' => ['Repairs', 'Pagkukumpuni', 'handyman'],
        'errands_delivery' => ['Errands & delivery', 'Utos at padala', 'delivery_dining'],
        'tutoring' => ['Tutoring', 'Pagtuturo', 'school'],
        'others' => ['Others', 'Iba pa', 'more_horiz'],
    ];

    public function run(): void
    {
        $sort = 0;

        foreach (self::CATEGORIES as $key => [$labelEn, $labelFil, $icon]) {
            $sort += 10;

            if (Category::query()->where('key', $key)->exists()) {
                continue;
            }

            Category::query()->create([
                'key' => $key,
                'label_en' => $labelEn,
                'label_fil' => $labelFil,
                'icon' => $icon,
                'sort' => $sort,
                'active' => true,
            ]);
        }
    }
}

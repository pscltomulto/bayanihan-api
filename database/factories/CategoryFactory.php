<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $label = fake()->randomElement([
            ['Pet sitting', 'Pagbantay ng alaga', 'paw'],
            ['Moving help', 'Tulong sa paglipat', 'truck'],
            ['Cooking', 'Pagluluto', 'chef-hat'],
            ['Painting', 'Pagpipintura', 'paintbrush'],
        ]);

        return [
            'key' => 'cat_'.fake()->unique()->lexify('????????'),
            'label_en' => $label[0],
            'label_fil' => $label[1],
            'icon' => $label[2],
            'sort' => fake()->numberBetween(100, 999),
            'active' => true,
        ];
    }
}

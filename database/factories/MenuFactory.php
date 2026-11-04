<?php

namespace Database\Factories;

use App\Models\Menu;
use App\Models\MenuCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Menu>
 */
class MenuFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'menu_category_id' => MenuCategory::factory(),
            'name' => Str::title(fake()->unique()->words(3, true)),
            'description' => fake()->sentence(),
            'photo_path' => null,
            'price' => fake()->numberBetween(5_000, 75_000),
            'is_available' => true,
        ];
    }
}

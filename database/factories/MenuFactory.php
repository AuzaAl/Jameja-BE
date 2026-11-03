<?php

namespace Database\Factories;

use App\Enums\Station;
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
            'price' => fake()->numberBetween(5_000, 75_000),
            'station' => fake()->randomElement([Station::Kitchen, Station::Bar]),
            'is_available' => true,
        ];
    }
}

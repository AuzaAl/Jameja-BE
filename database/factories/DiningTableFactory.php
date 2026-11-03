<?php

namespace Database\Factories;

use App\Enums\DiningTableStatus;
use App\Models\DiningTable;
use App\Models\Outlet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DiningTable>
 */
class DiningTableFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'area_id' => null,
            'code' => 'T'.fake()->unique()->numerify('###'),
            'name' => null,
            'capacity' => fake()->randomElement([2, 4, 6, 8]),
            'qr_token' => Str::uuid()->toString(),
            'status' => DiningTableStatus::Available,
            'is_active' => true,
        ];
    }
}

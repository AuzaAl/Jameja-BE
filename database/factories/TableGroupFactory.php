<?php

namespace Database\Factories;

use App\Enums\TableGroupStatus;
use App\Models\Outlet;
use App\Models\TableGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TableGroup>
 */
class TableGroupFactory extends Factory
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
            'name' => fake()->optional()->words(2, true),
            'status' => TableGroupStatus::Active,
            'opened_at' => now(),
            'closed_at' => null,
        ];
    }

    public function closed(): static
    {
        return $this->state([
            'status' => TableGroupStatus::Closed,
            'closed_at' => now(),
        ]);
    }
}

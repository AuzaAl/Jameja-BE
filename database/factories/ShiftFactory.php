<?php

namespace Database\Factories;

use App\Enums\ShiftStatus;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'opened_by' => User::factory(),
            'closed_by' => null,
            'status' => ShiftStatus::Open,
            'opening_cash' => 500_000,
            'expected_cash' => null,
            'counted_cash' => null,
            'cash_difference' => null,
            'total_sales' => 0,
            'cash_sales' => 0,
            'non_cash_sales' => 0,
            'total_refunds' => 0,
            'cash_refunds' => 0,
            'total_orders' => 0,
            'cash_breakdown' => null,
            'opening_notes' => null,
            'closing_notes' => null,
            'opened_at' => now(),
            'closed_at' => null,
        ];
    }

    public function closed(): static
    {
        return $this->state(fn (): array => [
            'status' => ShiftStatus::Closed,
            'closed_by' => User::factory(),
            'expected_cash' => 500_000,
            'counted_cash' => 500_000,
            'cash_difference' => 0,
            'closed_at' => now(),
        ]);
    }
}

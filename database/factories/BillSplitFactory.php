<?php

namespace Database\Factories;

use App\Enums\BillSplitType;
use App\Models\BillSplit;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BillSplit>
 */
class BillSplitFactory extends Factory
{
    protected $model = BillSplit::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $amount = $this->faker->numberBetween(10_000, 200_000);

        return [
            'order_id' => Order::factory(),
            'type' => BillSplitType::Item,
            'label' => 'Split '.Str::upper(Str::random(4)),
            'amount' => $amount,
            'paid_amount' => 0,
            'sort_order' => 0,
        ];
    }

    public function person(): static
    {
        return $this->state(['type' => BillSplitType::Person]);
    }
}

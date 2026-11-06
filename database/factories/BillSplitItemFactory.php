<?php

namespace Database\Factories;

use App\Models\BillSplit;
use App\Models\BillSplitItem;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BillSplitItem>
 */
class BillSplitItemFactory extends Factory
{
    protected $model = BillSplitItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = $this->faker->numberBetween(1, 2);

        return [
            'bill_split_id' => BillSplit::factory(),
            'order_item_id' => OrderItem::factory(),
            'quantity' => $quantity,
            'amount' => $this->faker->numberBetween(10_000, 100_000) * $quantity,
        ];
    }
}

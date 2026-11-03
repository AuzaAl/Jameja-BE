<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $subtotal = $this->faker->numberBetween(30_000, 500_000);
        $discount = 0;
        $total = $subtotal;

        return [
            'outlet_id' => Outlet::factory(),
            'dining_table_id' => DiningTable::factory(),
            'opened_by' => User::factory(),
            'code' => 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
            'status' => OrderStatus::Pending,
            'payment_status' => PaymentStatus::Unpaid,
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'total_amount' => $total,
            'notes' => null,
        ];
    }

    // ─── States ───────────────────────────────────────────────────────────────

    public function pending(): static
    {
        return $this->state(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid]);
    }

    public function preparing(): static
    {
        return $this->state(['status' => OrderStatus::Preparing, 'payment_status' => PaymentStatus::Unpaid]);
    }

    public function served(): static
    {
        return $this->state(['status' => OrderStatus::Served, 'payment_status' => PaymentStatus::Unpaid]);
    }

    public function paid(): static
    {
        return $this->state(['status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Unpaid]);
    }

    public function withDiscount(int $discountAmount): static
    {
        return $this->state(function (array $attributes) use ($discountAmount) {
            $discount = min($discountAmount, $attributes['subtotal']);

            return [
                'discount_amount' => $discount,
                'total_amount' => $attributes['subtotal'] - $discount,
            ];
        });
    }
}

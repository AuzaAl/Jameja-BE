<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'provider' => 'midtrans',
            'provider_order_id' => 'PAY-'.Str::upper(Str::random(12)),
            'provider_transaction_id' => null,
            'method' => 'qris',
            'status' => PaymentStatus::Pending,
            'amount' => $this->faker->numberBetween(20_000, 500_000),
            'currency' => 'IDR',
            'qr_string' => null,
            'qr_url' => null,
            'expires_at' => now()->addMinutes(15),
            'paid_at' => null,
            'failed_at' => null,
            'failure_reason' => null,
            'gateway_response' => null,
        ];
    }

    public function paid(): static
    {
        return $this->state([
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
        ]);
    }

    public function refunded(): static
    {
        return $this->state([
            'status' => PaymentStatus::Refunded,
            'paid_at' => now()->subMinutes(5),
            'refunded_at' => now(),
            'refund_reason' => 'Refund penuh',
        ]);
    }

    public function failed(): static
    {
        return $this->state([
            'status' => PaymentStatus::Failed,
            'failed_at' => now(),
            'failure_reason' => 'expire',
        ]);
    }
}

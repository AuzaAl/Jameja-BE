<?php

namespace Database\Factories;

use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\ServiceRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceRequest>
 */
class ServiceRequestFactory extends Factory
{
    protected $model = ServiceRequest::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'dining_table_id' => DiningTable::factory(),
            'order_id' => null,
            'type' => ServiceRequestType::CallWaiter,
            'status' => ServiceRequestStatus::Pending,
            'notes' => null,
            'request_count' => 1,
            'handled_by' => null,
            'handled_at' => null,
            'resolution_notes' => null,
        ];
    }

    public function bill(): static
    {
        return $this->state(fn (): array => [
            'type' => ServiceRequestType::RequestBill,
            'order_id' => Order::factory(),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => ServiceRequestStatus::Completed,
            'handled_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => [
            'status' => ServiceRequestStatus::Cancelled,
            'handled_at' => now(),
        ]);
    }
}

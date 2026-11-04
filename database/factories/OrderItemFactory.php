<?php

namespace Database\Factories;

use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $menu = Menu::factory()->create();
        $quantity = $this->faker->numberBetween(1, 3);
        $lineTotal = $menu->price * $quantity;

        return [
            'order_id' => Order::factory(),
            'menu_id' => $menu->id,
            'menu_name' => $menu->name,
            'unit_price' => $menu->price,
            'quantity' => $quantity,
            'line_total' => $lineTotal,
            'station' => $menu->station,
            'notes' => null,
        ];
    }
}

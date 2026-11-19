<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Events\WaiterOrderReady;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    Event::fake([WaiterOrderReady::class]);

    $this->outlet = Outlet::factory()->create();

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    $this->kitchen = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kitchen->assignRole(RoleEnum::Kitchen->value);
    $this->kitchenToken = outletTokenFor($this->kitchen, $this->outlet);

    $this->bar = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->bar->assignRole(RoleEnum::Bar->value);
    $this->barToken = outletTokenFor($this->bar, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Ordering,
    ]);

    $this->order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'total_amount' => 33_000,
    ]);

    $this->kitchenItem = OrderItem::factory()->create([
        'order_id' => $this->order->id,
        'menu_name' => 'Nasi Goreng',
        'unit_price' => 25_000,
        'quantity' => 1,
        'line_total' => 25_000,
        'station' => Station::Kitchen,
    ]);

    $this->barItem = OrderItem::factory()->create([
        'order_id' => $this->order->id,
        'menu_name' => 'Es Teh',
        'unit_price' => 8_000,
        'quantity' => 1,
        'line_total' => 8_000,
        'station' => Station::Bar,
    ]);
});

it('advances item statuses per station and derives the order status', function () {
    expect($this->kitchenItem->fresh()?->status)->toBe(OrderItemStatus::New)
        ->and($this->barItem->fresh()?->status)->toBe(OrderItemStatus::New);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Preparing->value);

    expect($this->kitchenItem->fresh()?->status)->toBe(OrderItemStatus::Preparing)
        ->and($this->barItem->fresh()?->status)->toBe(OrderItemStatus::New);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', ['status' => OrderStatus::Ready->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Preparing->value);

    expect($this->kitchenItem->fresh()?->status)->toBe(OrderItemStatus::Ready)
        ->and($this->barItem->fresh()?->status)->toBe(OrderItemStatus::New)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Processing);

    Event::assertNotDispatched(WaiterOrderReady::class);

    withBearerToken($this, $this->barToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Preparing->value);

    withBearerToken($this, $this->barToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', ['status' => OrderStatus::Ready->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Ready->value);

    expect($this->order->fresh()?->status)->toBe(OrderStatus::Ready)
        ->and($this->kitchenItem->fresh()?->status)->toBe(OrderItemStatus::Ready)
        ->and($this->barItem->fresh()?->status)->toBe(OrderItemStatus::Ready)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Ready);

    Event::assertDispatchedTimes(WaiterOrderReady::class, 1);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', ['status' => OrderStatus::Served->value])
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', ['status' => OrderStatus::Served->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Served->value);

    expect($this->order->fresh()?->status)->toBe(OrderStatus::Served)
        ->and($this->kitchenItem->fresh()?->status)->toBe(OrderItemStatus::Served)
        ->and($this->barItem->fresh()?->status)->toBe(OrderItemStatus::Served)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Payment);
});

it('resets the order to new and returns ready items to the KDS flow when items are appended', function () {
    $this->order->forceFill(['status' => OrderStatus::Ready])->save();
    $this->kitchenItem->forceFill(['status' => OrderItemStatus::Ready])->save();
    $this->barItem->forceFill(['status' => OrderItemStatus::Ready])->save();
    $this->table->update(['status' => DiningTableStatus::Ready]);

    withBearerToken($this, $this->waiterToken)
        ->withHeader('Idempotency-Key', 'append-after-ready')
        ->postJson('/api/orders/'.$this->order->id.'/items', [
            'items' => [['menu_id' => $this->kitchenItem->menu_id, 'quantity' => 1]],
        ])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::New->value);

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Ordering)
        ->and(OrderItem::query()->where('order_id', $this->order->id)->latest('id')->first()?->status)
        ->toBe(OrderItemStatus::New);
});

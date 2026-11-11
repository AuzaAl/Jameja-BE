<?php

use App\Enums\OrderStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->kitchen = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kitchen->assignRole(RoleEnum::Kitchen->value);
    $this->kitchenToken = outletTokenFor($this->kitchen, $this->outlet);

    $this->bar = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->bar->assignRole(RoleEnum::Bar->value);
    $this->barToken = outletTokenFor($this->bar, $this->outlet);

    $this->tableA = DiningTable::factory()->for($this->outlet)->create(['code' => 'T-A']);
    $this->tableB = DiningTable::factory()->for($this->outlet)->create(['code' => 'T-B']);
    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create();

    $this->newOrderWithBothStations = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->tableA->id,
        'opened_by' => $this->kasir->id,
        'code' => 'ORD-READ-A',
    ]);

    OrderItem::factory()->create([
        'order_id' => $this->newOrderWithBothStations->id,
        'menu_name' => 'Nasi Goreng',
        'station' => Station::Kitchen,
        'quantity' => 1,
        'unit_price' => 25_000,
        'line_total' => 25_000,
    ]);

    OrderItem::factory()->create([
        'order_id' => $this->newOrderWithBothStations->id,
        'menu_name' => 'Es Teh',
        'station' => Station::Bar,
        'quantity' => 1,
        'unit_price' => 8_000,
        'line_total' => 8_000,
    ]);

    $this->barOnlyOrder = Order::factory()->preparing()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->tableB->id,
        'opened_by' => $this->kasir->id,
        'code' => 'ORD-READ-B',
    ]);

    OrderItem::factory()->create([
        'order_id' => $this->barOnlyOrder->id,
        'menu_name' => 'Jus Alpukat',
        'station' => Station::Bar,
        'quantity' => 1,
        'unit_price' => 20_000,
        'line_total' => 20_000,
    ]);

    $this->otherOutletOrder = Order::factory()->newOrder()->create([
        'outlet_id' => $this->otherOutlet->id,
        'dining_table_id' => $otherTable->id,
        'code' => 'ORD-READ-OTHER',
    ]);

    OrderItem::factory()->create([
        'order_id' => $this->otherOutletOrder->id,
        'menu_name' => 'Nasi Uduk',
        'station' => Station::Kitchen,
        'quantity' => 1,
        'unit_price' => 20_000,
        'line_total' => 20_000,
    ]);
});

it('lists outlet orders with pagination, status, station, and search filters', function () {
    $response = withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders?per_page=1');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('data.0.outlet_id', $this->outlet->id);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders?status='.OrderStatus::New->value)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->newOrderWithBothStations->id);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders?station=bar')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders?search=ORD-READ-B')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->barOnlyOrder->id);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders?search=T-A')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->newOrderWithBothStations->id);
});

it('limits KDS kitchen and bar users to orders and items from their own station', function () {
    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/orders')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->newOrderWithBothStations->id)
        ->assertJsonCount(1, 'data.0.items')
        ->assertJsonPath('data.0.items.0.station', Station::Kitchen->value);

    withBearerToken($this, $this->barToken)
        ->getJson('/api/orders')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.items.0.station', Station::Bar->value);

    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/orders?station=bar')
        ->assertForbidden();
});

it('shows order detail with outlet scoping and KDS station authorization', function () {
    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders/'.$this->newOrderWithBothStations->id)
        ->assertOk()
        ->assertJsonPath('data.id', $this->newOrderWithBothStations->id)
        ->assertJsonPath('data.dining_table.code', 'T-A')
        ->assertJsonCount(2, 'data.items');

    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/orders/'.$this->newOrderWithBothStations->id)
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.station', Station::Kitchen->value);

    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/orders/'.$this->barOnlyOrder->id)
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders/'.$this->otherOutletOrder->id)
        ->assertNotFound();
});

it('excludes terminal orders from the default KDS snapshot but allows an explicit status query', function () {
    $paidOrder = Order::factory()->paid()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->tableA->id,
        'code' => 'ORD-READ-PAID',
    ]);

    OrderItem::factory()->create([
        'order_id' => $paidOrder->id,
        'menu_name' => 'Sate Ayam',
        'station' => Station::Kitchen,
        'quantity' => 1,
        'unit_price' => 30_000,
        'line_total' => 30_000,
    ]);

    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/orders')
        ->assertOk()
        ->assertJsonMissing(['id' => $paidOrder->id]);

    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/orders?status='.OrderStatus::Paid->value)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $paidOrder->id);
});

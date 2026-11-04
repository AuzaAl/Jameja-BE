<?php

use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create();

    $this->menu = Menu::factory()->create([
        'menu_category_id' => MenuCategory::factory()->create(['station' => Station::Kitchen])->id,
        'name' => 'Paket Makan',
        'price' => 90_000,
    ]);

    $this->extraMenu = Menu::factory()->create([
        'menu_category_id' => MenuCategory::factory()->create(['station' => Station::Bar])->id,
        'name' => 'Minuman',
        'price' => 10_000,
    ]);
});

it('calculates service charge, tax, and rounding from operational settings ([10.11])', function () {
    OperationalSetting::factory()->for($this->outlet)->create([
        'tax_percent' => 10,
        'service_charge_percent' => 5,
        'rounding_increment' => 500,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-charges-1')
        ->postJson('/api/orders', [
            'dining_table_id' => $this->table->id,
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 1]],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.order.subtotal', 90_000)
        ->assertJsonPath('data.order.service_charge_percent', 5)
        ->assertJsonPath('data.order.service_charge_amount', 4_500)
        ->assertJsonPath('data.order.tax_percent', 10)
        ->assertJsonPath('data.order.tax_amount', 9_450)
        ->assertJsonPath('data.order.rounding_increment', 500)
        ->assertJsonPath('data.order.rounding_amount', 50)
        ->assertJsonPath('data.order.total_amount', 104_000);

    $order = Order::query()->where('dining_table_id', $this->table->id)->firstOrFail();

    expect($order->subtotal)->toBe(90_000)
        ->and($order->service_charge_amount)->toBe(4_500)
        ->and($order->tax_amount)->toBe(9_450)
        ->and($order->rounding_amount)->toBe(50)
        ->and($order->total_amount)->toBe(104_000);
});

it('keeps the operational rate snapshot stable when settings change mid-session ([10.11])', function () {
    $setting = OperationalSetting::factory()->for($this->outlet)->create([
        'tax_percent' => 10,
        'service_charge_percent' => 5,
        'rounding_increment' => 500,
    ]);

    $orderId = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-charges-2')
        ->postJson('/api/orders', [
            'dining_table_id' => $this->table->id,
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 1]],
        ])
        ->assertCreated()
        ->json('data.order.id');

    $setting->update([
        'tax_percent' => 0,
        'service_charge_percent' => 0,
        'rounding_increment' => 0,
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-charges-3')
        ->postJson('/api/orders/'.$orderId.'/items', [
            'items' => [['menu_id' => $this->extraMenu->id, 'quantity' => 1]],
        ])
        ->assertOk()
        ->assertJsonPath('data.order.subtotal', 100_000)
        ->assertJsonPath('data.order.service_charge_percent', 5)
        ->assertJsonPath('data.order.service_charge_amount', 5_000)
        ->assertJsonPath('data.order.tax_percent', 10)
        ->assertJsonPath('data.order.tax_amount', 10_500)
        ->assertJsonPath('data.order.rounding_increment', 500)
        ->assertJsonPath('data.order.rounding_amount', 0)
        ->assertJsonPath('data.order.total_amount', 115_500);

    $order = Order::query()->findOrFail($orderId);

    expect((float) $order->service_charge_percent)->toBe(5.0)
        ->and((float) $order->tax_percent)->toBe(10.0)
        ->and($order->rounding_increment)->toBe(500);
});

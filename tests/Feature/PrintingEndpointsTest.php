<?php

use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Jobs\PrintReceipt;
use App\Jobs\PrintStationTicket;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();

    $this->admin = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create(['code' => 'T-01']);
    $category = MenuCategory::factory()->create();
    $this->menu = Menu::factory()->create([
        'menu_category_id' => $category->id,
        'name' => 'Butter Chicken',
        'price' => 50_000,
        'station' => Station::Kitchen,
    ]);
});

it('returns receipt payload without dispatching jobs when printing agent is disabled', function () {
    Queue::fake();
    config([
        'printing.enabled' => false,
        'printing.receipts_enabled' => false,
    ]);

    $open = withBearerToken($this, $this->kasirToken)->postJson('/api/tables/'.$this->table->id.'/open');
    $orderId = (int) $open->json('data.session.id');

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'print-test-items-1')
        ->postJson('/api/orders/'.$orderId.'/items', [
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 2]],
        ])
        ->assertOk();

    $res = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$orderId.'/print-receipt');

    $res->assertOk()
        ->assertJsonPath('data.dispatched', false)
        ->assertJsonPath('data.agent_enabled', false)
        ->assertJsonPath('data.document_type', 'guest_check')
        ->assertJsonPath('data.payload.order.id', $orderId);

    Queue::assertNotPushed(PrintReceipt::class);
    Queue::assertNotPushed(PrintStationTicket::class);
});

it('dispatches PrintReceipt automatically when paid and supports manual ticket/receipt reprint when enabled', function () {
    Queue::fake();
    config([
        'printing.enabled' => true,
        'printing.receipts_enabled' => true,
    ]);

    $open = withBearerToken($this, $this->kasirToken)->postJson('/api/tables/'.$this->table->id.'/open');
    $orderId = (int) $open->json('data.session.id');

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'print-test-items-2')
        ->postJson('/api/orders/'.$orderId.'/items', [
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 1]],
        ])
        ->assertOk();

    $order = Order::query()->findOrFail($orderId);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'print-test-pay-1')
        ->postJson('/api/orders/'.$orderId.'/payments/manual', [
            'amount' => (int) $order->total_amount,
            'method' => 'cash',
        ])
        ->assertCreated();

    Queue::assertPushed(PrintReceipt::class);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$orderId.'/print-ticket')
        ->assertOk()
        ->assertJsonPath('data.dispatched', true)
        ->assertJsonPath('data.stations.0', 'kitchen');

    Queue::assertPushed(PrintStationTicket::class);
});

it('exposes printing agent test endpoint to admin while denying kasir', function () {
    config(['printing.enabled' => false]);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/printing/test')
        ->assertForbidden();

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/printing/test')
        ->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.reachable', false);
});

it('strips ESC/POS control characters from receipt print payloads', function () {
    config(['printing.enabled' => false]);

    $this->table->forceFill(['name' => "VIP\x1B[1"])->save();
    $order = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'opened_by' => $this->kasir->id,
        'notes' => "Catatan\x1D!\nLantai 2",
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->menu->id,
        'menu_name' => "Kari\x00 Spesial",
        'station' => Station::Kitchen,
        'notes' => "Tanpa\x7F bawang",
    ]);

    $res = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$order->id.'/print-receipt')
        ->assertOk();

    expect($res->json('data.payload.order.notes'))->toBe('Catatan! Lantai 2')
        ->and($res->json('data.payload.order.table.name'))->toBe('VIP[1')
        ->and($res->json('data.payload.items.0.menu_name'))->toBe('Kari Spesial')
        ->and($res->json('data.payload.items.0.notes'))->toBe('Tanpa bawang');
});

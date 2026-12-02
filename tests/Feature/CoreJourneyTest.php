<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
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
        'menu_category_id' => MenuCategory::factory()->create()->id,
        'name' => 'Ayam Goreng',
        'price' => 30_000,
    ]);
});

it('completes the full core restaurant journey from table session open, adding items, service, payment, to table close ([15.1])', function () {
    // 1. Open table session
    $openResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$this->table->id.'/open');

    $openResponse->assertCreated()
        ->assertJsonPath('data.table.status', DiningTableStatus::Occupied->value);

    expect($this->table->fresh()->status)->toBe(DiningTableStatus::Occupied);

    $orderId = $openResponse->json('data.session.id');

    // 2. Add items to the table session order
    $orderResponse = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'journey-add-items-1')
        ->postJson('/api/orders/'.$orderId.'/items', [
            'items' => [
                ['menu_id' => $this->menu->id, 'quantity' => 2],
            ],
        ]);

    $orderResponse->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::New->value)
        ->assertJsonPath('data.order.subtotal', 60_000);

    // 3. Advance order status through preparing -> ready -> served
    withBearerToken($this, $this->kasirToken)
        ->patchJson('/api/orders/'.$orderId.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertOk();

    withBearerToken($this, $this->kasirToken)
        ->patchJson('/api/orders/'.$orderId.'/status', ['status' => OrderStatus::Ready->value])
        ->assertOk();

    withBearerToken($this, $this->kasirToken)
        ->patchJson('/api/orders/'.$orderId.'/status', ['status' => OrderStatus::Served->value])
        ->assertOk();

    // 4. Pay order (manual payment cash)
    $paymentResponse = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'core-journey-pay-1')
        ->postJson('/api/orders/'.$orderId.'/payments/manual', [
            'amount' => 60_000,
            'method' => 'cash',
            'reference' => 'CASH-JOURNEY-01',
        ]);

    $paymentResponse->assertCreated()
        ->assertJsonPath('data.order.payment_status', PaymentStatus::Paid->value);

    // 5. Close table session
    $closeResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$this->table->id.'/close');

    $closeResponse->assertOk()
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value);

    expect($this->table->fresh()->status)->toBe(DiningTableStatus::Available);
});

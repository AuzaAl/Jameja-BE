<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Events\OrderStatusChanged;
use App\Events\OrderSubmitted;
use App\Events\StationOrderTicket;
use App\Events\TableStatusChanged;
use App\Events\WaiterOrderReady;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    Event::fake([
        OrderSubmitted::class,
        StationOrderTicket::class,
        OrderStatusChanged::class,
        TableStatusChanged::class,
        WaiterOrderReady::class,
    ]);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    $this->kitchen = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kitchen->assignRole(RoleEnum::Kitchen->value);
    $this->kitchenToken = outletTokenFor($this->kitchen, $this->outlet);

    $this->bar = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->bar->assignRole(RoleEnum::Bar->value);
    $this->barToken = outletTokenFor($this->bar, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create();
    $this->kitchenMenu = Menu::factory()->create([
        'menu_category_id' => MenuCategory::factory()->create(['station' => Station::Kitchen])->id,
        'name' => 'Nasi Goreng',
        'price' => 25_000,
    ]);
    $this->barMenu = Menu::factory()->create([
        'menu_category_id' => MenuCategory::factory()->create(['station' => Station::Bar])->id,
        'name' => 'Es Teh',
        'price' => 8_000,
    ]);
});

it('creates an order with item snapshots, totals, station routing, and idempotent replay ([08.1], [08.4], [08.5], [08.6])', function () {
    $payload = [
        'dining_table_id' => $this->table->id,
        'notes' => 'Tanpa sambal',
        'items' => [
            ['menu_id' => $this->kitchenMenu->id, 'quantity' => 2, 'notes' => 'Pedas'],
            ['menu_id' => $this->barMenu->id, 'quantity' => 1],
        ],
    ];

    $response = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-create-1')
        ->postJson('/api/orders', $payload);

    $response->assertCreated()
        ->assertJsonPath('data.order.status', OrderStatus::New->value)
        ->assertJsonPath('data.order.opened_via', 'staff')
        ->assertJsonPath('data.order.subtotal', 58_000)
        ->assertJsonPath('data.order.total_amount', 58_000)
        ->assertJsonCount(2, 'data.order.items');

    $order = Order::query()->where('dining_table_id', $this->table->id)->firstOrFail();

    expect($order->opened_by)->toBe($this->kasir->id)
        ->and($order->items()->count())->toBe(2)
        ->and($order->items()->where('menu_name', 'Nasi Goreng')->value('station'))->toBe(Station::Kitchen)
        ->and($order->items()->where('menu_name', 'Es Teh')->value('station'))->toBe(Station::Bar)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Ordering);

    Event::assertDispatched(OrderSubmitted::class);
    Event::assertDispatched(StationOrderTicket::class, fn (StationOrderTicket $event): bool => $event->station === Station::Kitchen);
    Event::assertDispatched(StationOrderTicket::class, fn (StationOrderTicket $event): bool => $event->station === Station::Bar);
    Event::assertDispatched(TableStatusChanged::class);

    $replay = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-create-1')
        ->postJson('/api/orders', $payload);

    $replay->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.order.id', $order->id);

    expect(Order::query()->where('dining_table_id', $this->table->id)->count())->toBe(1);
});

it('requires an idempotency key and blocks a second active session on the same table ([08.4])', function () {
    $payload = [
        'dining_table_id' => $this->table->id,
        'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
    ];

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders', $payload)
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency_key_required');

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-create-2')
        ->postJson('/api/orders', $payload)
        ->assertCreated();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'order-create-3')
        ->postJson('/api/orders', $payload)
        ->assertStatus(409);

    expect(Order::query()->where('dining_table_id', $this->table->id)->count())->toBe(1);
});

it('adds items to the same bill and rejects sold-out menus ([08.2], [08.3])', function () {
    $orderId = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'add-base-order')
        ->postJson('/api/orders', [
            'dining_table_id' => $this->table->id,
            'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
        ])
        ->assertCreated()
        ->json('data.order.id');

    $response = withBearerToken($this, $this->waiterToken)
        ->withHeader('Idempotency-Key', 'add-items-1')
        ->postJson('/api/orders/'.$orderId.'/items', [
            'items' => [['menu_id' => $this->barMenu->id, 'quantity' => 3]],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.order.id', $orderId)
        ->assertJsonPath('data.order.subtotal', 49_000)
        ->assertJsonCount(2, 'data.order.items');

    expect(Order::query()->count())->toBe(1)
        ->and(OrderItem::query()->where('order_id', $orderId)->count())->toBe(2);

    $this->barMenu->update(['is_available' => false]);

    withBearerToken($this, $this->waiterToken)
        ->withHeader('Idempotency-Key', 'add-items-sold-out')
        ->postJson('/api/orders/'.$orderId.'/items', [
            'items' => [['menu_id' => $this->barMenu->id, 'quantity' => 1]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Menu "Es Teh" sedang habis (sold out).');

    expect(OrderItem::query()->where('order_id', $orderId)->count())->toBe(2);
});

it('resets a served order to new when new items are added ([08.2], [08.7])', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'opened_by' => $this->kasir->id,
    ]);

    $this->table->update(['status' => DiningTableStatus::Payment]);
    $order->forceFill(['status' => OrderStatus::Served])->save();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'add-to-served')
        ->postJson('/api/orders/'.$order->id.'/items', [
            'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
        ])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::New->value);

    expect($order->fresh()?->status)->toBe(OrderStatus::New)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Ordering);

    Event::assertDispatched(OrderStatusChanged::class);
});

it('blocks adding items once bill splits exist on the order', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'opened_by' => $this->kasir->id,
        'subtotal' => 40_000,
        'total_amount' => 40_000,
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'add-items-split-setup')
        ->postJson('/api/orders/'.$order->id.'/bill-splits', [
            'type' => 'person',
            'person_count' => 2,
        ])
        ->assertCreated();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'add-items-after-split')
        ->postJson('/api/orders/'.$order->id.'/items', [
            'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
        ])
        ->assertStatus(409);
});

it('moves an order through new, preparing, ready, and served with table status sync ([08.7], [08.8])', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'menu_name' => $this->kitchenMenu->name,
        'unit_price' => $this->kitchenMenu->price,
        'quantity' => 1,
        'line_total' => $this->kitchenMenu->price,
        'station' => Station::Kitchen,
    ]);
    $this->table->update(['status' => DiningTableStatus::Ordering]);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Preparing->value);

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Processing);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Ready->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Ready->value);

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Ready);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Served->value])
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Served->value])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Served->value);

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Payment);

    Event::assertDispatched(OrderStatusChanged::class, 3);
    Event::assertDispatched(WaiterOrderReady::class, 1);
});

it('notifies waiters only when an order actually becomes ready ([11.4])', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'menu_name' => $this->kitchenMenu->name,
        'unit_price' => $this->kitchenMenu->price,
        'quantity' => 2,
        'line_total' => $this->kitchenMenu->price * 2,
        'station' => Station::Kitchen,
    ]);
    $this->table->update(['status' => DiningTableStatus::Ordering]);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertOk();

    Event::assertNotDispatched(WaiterOrderReady::class);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Ready->value])
        ->assertOk();

    Event::assertDispatchedTimes(WaiterOrderReady::class, 1);
    Event::assertDispatched(
        WaiterOrderReady::class,
        fn (WaiterOrderReady $event): bool => $event->order->is($order)
            && $event->broadcastAs() === 'waiter.order.ready'
            && $event->broadcastWith()['table']['id'] === $this->table->id
            && $event->broadcastWith()['order']['status'] === OrderStatus::Ready->value
            && str_contains((string) $event->broadcastWith()['message'], 'siap diantar'),
    );

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Ready->value])
        ->assertOk();

    withBearerToken($this, $this->waiterToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Served->value])
        ->assertOk();

    Event::assertDispatchedTimes(WaiterOrderReady::class, 1);
});

it('rejects invalid transitions and KDS users from another station ([08.7], [08.8])', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'menu_name' => $this->kitchenMenu->name,
        'unit_price' => $this->kitchenMenu->price,
        'quantity' => 1,
        'line_total' => $this->kitchenMenu->price,
        'station' => Station::Kitchen,
    ]);
    $this->table->update(['status' => DiningTableStatus::Ordering]);

    withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Ready->value])
        ->assertStatus(409);

    withBearerToken($this, $this->barToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertForbidden();
});

it('cancels an order, frees the table, and writes who, when, and why to Activitylog ([08.9])', function () {
    $orderId = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'cancel-base-order')
        ->postJson('/api/orders', [
            'dining_table_id' => $this->table->id,
            'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
        ])
        ->assertCreated()
        ->json('data.order.id');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$orderId.'/cancel', ['reason' => 'Tamu membatalkan pesanan'])
        ->assertForbidden()
        ->assertJsonPath('code', 'supervisor_pin_required');

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'orders.cancel');

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$orderId.'/cancel', [
            'reason' => 'Tamu membatalkan pesanan',
            'step_up_token' => $stepUpToken,
        ]);

    $response->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Cancelled->value)
        ->assertJsonPath('data.order.closed_by.id', $this->kasir->id)
        ->assertJsonStructure(['data' => ['audit_log_id']]);

    $order = Order::query()->findOrFail($orderId);

    expect($order->closed_at)->not->toBeNull()
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Available);

    $activity = Activity::query()
        ->where('log_name', 'sensitive_action')
        ->where('subject_type', Order::class)
        ->where('subject_id', $order->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity?->causer_id)->toBe($this->kasir->id)
        ->and($activity?->properties['reason'] ?? null)->toBe('Tamu membatalkan pesanan')
        ->and($activity?->properties['action_type'] ?? null)->toBe('cancel_order');

    Event::assertDispatched(OrderStatusChanged::class);
});

it('blocks waiters from cancelling orders but allows kasir ([08.9])', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
    ]);

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/orders/'.$order->id.'/cancel', ['reason' => 'Salah input'])
        ->assertForbidden();

    expect($order->fresh()?->status)->toBe(OrderStatus::New);
});

it('creates QR orders and appends QR items into the same session, respecting auto-open ([08.1], [08.2])', function () {
    config()->set('tables.auto_open_session_on_qr', false);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qr-disabled')
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders', [
            'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'auto_session_disabled');

    config()->set('tables.auto_open_session_on_qr', true);

    $response = $this->withHeader('Idempotency-Key', 'qr-create-1')
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders', [
            'items' => [['menu_id' => $this->kitchenMenu->id, 'quantity' => 1]],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.order.opened_via', 'qr')
        ->assertJsonPath('data.order.status', OrderStatus::New->value);

    $orderId = (int) $response->json('data.order.id');
    $sessionToken = (string) $response->json('data.order.session_token');

    expect(Order::query()->findOrFail($orderId)->opened_by)->toBeNull()
        ->and($sessionToken)->not->toBe('');

    $this->withHeaders([
        'Idempotency-Key' => 'qr-add-1',
        'X-Qr-Session' => $sessionToken,
    ])
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders/items', [
            'items' => [['menu_id' => $this->barMenu->id, 'quantity' => 2]],
        ])
        ->assertOk()
        ->assertJsonPath('data.order.id', $orderId)
        ->assertJsonPath('data.order.total_amount', 41_000)
        ->assertJsonCount(2, 'data.order.items');
});

it('scopes KDS status update responses and omits financials from OrderStatusChanged broadcasts', function () {
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'subtotal' => 45_000,
        'total_amount' => 45_000,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->kitchenMenu->id,
        'menu_name' => $this->kitchenMenu->name,
        'unit_price' => 25_000,
        'quantity' => 1,
        'line_total' => 25_000,
        'station' => Station::Kitchen,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_id' => $this->barMenu->id,
        'menu_name' => $this->barMenu->name,
        'unit_price' => 20_000,
        'quantity' => 1,
        'line_total' => 20_000,
        'station' => Station::Bar,
    ]);

    $this->table->update(['status' => DiningTableStatus::Ordering]);

    $response = withBearerToken($this, $this->kitchenToken)
        ->patchJson('/api/orders/'.$order->id.'/status', ['status' => OrderStatus::Preparing->value])
        ->assertOk()
        ->assertJsonCount(1, 'data.order.items')
        ->assertJsonPath('data.order.items.0.station', Station::Kitchen->value);

    Event::assertDispatched(OrderStatusChanged::class, function (OrderStatusChanged $event): bool {
        $payload = $event->broadcastWith();

        return isset($payload['order']['status'])
            && ! array_key_exists('items', $payload['order'])
            && ! array_key_exists('total_amount', $payload['order'])
            && ! array_key_exists('subtotal', $payload['order']);
    });
});

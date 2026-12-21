<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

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
});

it('opens a table session, occupies the table, and broadcasts it ([07.1], [07.5])', function () {
    Event::fake([TableStatusChanged::class]);

    $table = DiningTable::factory()->for($this->outlet)->create();

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/open', ['notes' => 'Tamu 4 orang']);

    $response->assertCreated()
        ->assertJsonPath('data.table.status', DiningTableStatus::Occupied->value)
        ->assertJsonPath('data.session.status', OrderStatus::New->value)
        ->assertJsonPath('data.session.payment_status', PaymentStatus::Unpaid->value)
        ->assertJsonPath('data.session.opened_via', 'staff')
        ->assertJsonPath('data.session.notes', 'Tamu 4 orang')
        ->assertJsonPath('data.session.opened_by.id', $this->kasir->id);

    $order = Order::query()->where('dining_table_id', $table->id)->firstOrFail();

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Occupied)
        ->and($order->opened_by)->toBe($this->kasir->id)
        ->and($order->total_amount)->toBe(0);

    Event::assertDispatched(
        TableStatusChanged::class,
        fn (TableStatusChanged $event): bool => $event->table->id === $table->id
            && $event->previousStatus === DiningTableStatus::Available
            && $event->table->status === DiningTableStatus::Occupied,
    );

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/open')
        ->assertStatus(409);
});

it('validates outlet access and permissions when opening a table ([07.1])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create();
    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create();

    withBearerToken($this, $this->kitchenToken)
        ->postJson('/api/tables/'.$table->id.'/open')
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$otherTable->id.'/open')
        ->assertNotFound();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$table->id.'/open')
        ->assertCreated();
});

it('closes a paid session and returns the table to available ([07.2], [07.5])', function () {
    Event::fake([TableStatusChanged::class]);

    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $session = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->served()
        ->create([
            'payment_status' => PaymentStatus::Paid,
            'subtotal' => 100_000,
            'discount_amount' => 0,
            'total_amount' => 100_000,
            'paid_amount' => 100_000,
        ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/close', ['reason' => 'Pembayaran lunas']);

    $response->assertOk()
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.session.id', $session->id)
        ->assertJsonPath('data.session.status', OrderStatus::Paid->value);

    $session->refresh();

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Available)
        ->and($session->status)->toBe(OrderStatus::Paid)
        ->and($session->closed_by)->toBe($this->kasir->id)
        ->and($session->closed_at)->not->toBeNull();

    Event::assertDispatched(
        TableStatusChanged::class,
        fn (TableStatusChanged $event): bool => $event->table->id === $table->id
            && $event->previousStatus === DiningTableStatus::Payment
            && $event->table->status === DiningTableStatus::Available,
    );
});

it('blocks closing a table while the session is unpaid ([07.2])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
    ]);

    $session = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create();

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/close')
        ->assertStatus(409);

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Occupied)
        ->and($session->fresh()?->status)->toBe(OrderStatus::New);
});

it('blocks closing a refunded session until the order is cancelled ([10.12])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $session = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->served()
        ->create(['payment_status' => PaymentStatus::Refunded]);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/close')
        ->assertStatus(409);

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Payment)
        ->and($session->fresh()?->status)->toBe(OrderStatus::Served)
        ->and($session->fresh()?->payment_status)->toBe(PaymentStatus::Refunded);
});

it('enforces the table status flow and payment permission ([07.4])', function () {
    Event::fake([TableStatusChanged::class]);

    $table = DiningTable::factory()->for($this->outlet)->create();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$table->id.'/open')
        ->assertCreated();

    withBearerToken($this, $this->waiterToken)
        ->putJson('/api/tables/'.$table->id.'/status', ['status' => DiningTableStatus::Ready->value])
        ->assertStatus(409);

    withBearerToken($this, $this->waiterToken)
        ->putJson('/api/tables/'.$table->id.'/status', ['status' => DiningTableStatus::Occupied->value])
        ->assertStatus(409);

    foreach ([
        DiningTableStatus::Ordering,
        DiningTableStatus::Processing,
        DiningTableStatus::Ready,
    ] as $status) {
        withBearerToken($this, $this->waiterToken)
            ->putJson('/api/tables/'.$table->id.'/status', ['status' => $status->value])
            ->assertOk()
            ->assertJsonPath('data.status', $status->value);
    }

    withBearerToken($this, $this->waiterToken)
        ->putJson('/api/tables/'.$table->id.'/status', ['status' => DiningTableStatus::Payment->value])
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->putJson('/api/tables/'.$table->id.'/status', ['status' => DiningTableStatus::Payment->value])
        ->assertOk()
        ->assertJsonPath('data.status', DiningTableStatus::Payment->value);

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Payment);

    Event::assertDispatchedTimes(TableStatusChanged::class, 5);
});

it('returns a table session summary with orders, bill, and status ([07.4], [07.6])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Ordering,
    ]);

    Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->paid()
        ->create([
            'subtotal' => 50_000,
            'total_amount' => 50_000,
        ]);

    $active = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create([
            'subtotal' => 100_000,
            'discount_amount' => 10_000,
            'total_amount' => 90_000,
        ]);

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/tables/'.$table->id.'/summary')
        ->assertOk()
        ->assertJsonPath('data.status', DiningTableStatus::Ordering->value)
        ->assertJsonPath('data.active_session.id', $active->id)
        ->assertJsonPath('data.total_bill', 90_000)
        ->assertJsonPath('data.unpaid_total', 90_000)
        ->assertJsonPath('data.orders_count', 2)
        ->assertJsonCount(2, 'data.orders');

    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create();

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/tables/'.$otherTable->id.'/summary')
        ->assertNotFound();
});

it('auto-opens a session on first QR use only when enabled ([07.3])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create();

    config(['tables.auto_open_session_on_qr' => false]);

    $this->postJson('/api/qr/'.$table->qr_token.'/session')
        ->assertStatus(409)
        ->assertJsonPath('code', 'auto_session_disabled');

    expect(Order::query()->count())->toBe(0)
        ->and($table->fresh()?->status)->toBe(DiningTableStatus::Available);

    Event::fake([TableStatusChanged::class]);
    config(['tables.auto_open_session_on_qr' => true]);

    $first = $this->postJson('/api/qr/'.$table->qr_token.'/session');

    $first->assertCreated()
        ->assertJsonPath('data.created', true)
        ->assertJsonPath('data.table.status', DiningTableStatus::Occupied->value)
        ->assertJsonPath('data.session.opened_via', 'qr')
        ->assertJsonPath('data.session.opened_by', null);

    $sessionId = $first->json('data.session.id');

    $this->postJson('/api/qr/'.$table->qr_token.'/session')
        ->assertOk()
        ->assertJsonPath('data.created', false)
        ->assertJsonPath('data.session.id', $sessionId);

    expect(Order::query()->count())->toBe(1)
        ->and($table->fresh()?->status)->toBe(DiningTableStatus::Occupied);

    Event::assertDispatchedTimes(TableStatusChanged::class, 1);

    $this->postJson('/api/qr/not-a-real-token/session')->assertNotFound();
});

it('broadcasts table changes on the outlet tables channel ([07.5])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
    ]);

    $event = new TableStatusChanged($table, DiningTableStatus::Available);

    $payload = $event->broadcastWith();

    expect($event->broadcastOn())->toHaveCount(1)
        ->and($event->broadcastOn()[0]->name)->toBe('private-outlet.'.$this->outlet->id.'.tables')
        ->and($event->broadcastAs())->toBe('table.status.changed')
        ->and($payload['outlet_id'])->toBe($this->outlet->id)
        ->and($payload['previous_status'])->toBe(DiningTableStatus::Available->value)
        ->and($payload['table']['id'])->toBe($table->id)
        ->and($payload['table']['code'])->toBe($table->code)
        ->and($payload['table']['status'])->toBe(DiningTableStatus::Occupied->value);
});

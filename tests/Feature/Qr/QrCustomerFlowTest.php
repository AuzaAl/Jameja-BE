<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\Station;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\TableGroup;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'tables.auto_open_session_on_qr' => true,
        'payment.default' => 'midtrans',
        'payment.gateways.midtrans.server_key' => 'server-key',
        'payment.gateways.midtrans.base_url' => 'https://api.sandbox.midtrans.com',
        'payment.gateways.midtrans.qris_expiry_minutes' => 15,
        'payment.gateways.midtrans.timeout' => 5,
    ]);

    $this->outlet = Outlet::factory()->create();
    $this->table = DiningTable::factory()->for($this->outlet)->create();

    $this->category = MenuCategory::factory()->create([
        'name' => 'Makanan',
        'station' => Station::Kitchen,
        'is_active' => true,
    ]);

    $this->menu = Menu::factory()->create([
        'menu_category_id' => $this->category->id,
        'name' => 'Nasi Goreng',
        'price' => 25_000,
        'is_available' => true,
    ]);
});

it('serves the public table menu without exposing staff-only table fields', function () {
    $response = $this->getJson('/api/qr/'.$this->table->qr_token.'/menu')
        ->assertOk()
        ->assertJsonPath('data.table.id', $this->table->id)
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.categories.0.name', 'Makanan')
        ->assertJsonPath('data.categories.0.menus.0.name', 'Nasi Goreng')
        ->assertJsonPath('data.categories.0.menus.0.is_available', true);

    expect($response->json('data.table'))->not->toHaveKey('qr_token')
        ->and($response->json('data.categories.0.menus.0'))->not->toHaveKey('station');

    $this->getJson('/api/qr/not-a-real-token/menu')->assertNotFound();

    $this->table->update(['is_active' => false]);

    $this->getJson('/api/qr/'.$this->table->qr_token.'/menu')->assertStatus(409);
});

it('shows the customer session and bill, opens on QR, and keeps internal notes private', function () {
    $this->getJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertOk()
        ->assertJsonPath('data.session', null)
        ->assertJsonPath('data.latest_payment', null);

    $open = $this->postJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertCreated()
        ->assertJsonPath('data.created', true)
        ->assertJsonPath('data.session.status', OrderStatus::New->value);

    expect($open->json('data.session'))->not->toHaveKey('notes')
        ->and($open->json('data.session'))->not->toHaveKey('opened_by');

    $sessionId = (int) $open->json('data.session.id');
    $sessionToken = (string) $open->json('data.session.session_token');

    expect($sessionToken)->not->toBe('');

    $this->withHeaders([
        'Idempotency-Key' => 'qr-customer-add-items',
        'X-Qr-Session' => $sessionToken,
    ])
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders/items', [
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 2, 'notes' => 'Pedas']],
        ])
        ->assertOk()
        ->assertJsonPath('data.order.id', $sessionId)
        ->assertJsonPath('data.order.source', 'qr')
        ->assertJsonPath('data.order.total_amount', 50_000)
        ->assertJsonPath('data.order.items.0.status', 'new')
        ->assertJsonPath('data.order.items.0.notes', 'Pedas');

    $session = $this->getJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertOk()
        ->assertJsonPath('data.session.id', $sessionId)
        ->assertJsonPath('data.session.total_amount', 50_000)
        ->assertJsonPath('data.session.remaining_amount', 50_000)
        ->assertJsonCount(1, 'data.session.items');

    expect($session->json('data.session.items.0'))->not->toHaveKey('station')
        ->and($session->json('data.session'))->not->toHaveKey('opened_by');
});

it('creates and displays a scoped QRIS payment from the table token', function () {
    $this->withHeader('Idempotency-Key', 'qr-customer-order')
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders', [
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 1]],
        ])
        ->assertCreated();

    $order = Order::query()->where('dining_table_id', $this->table->id)->firstOrFail();

    Http::fake([
        'api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '201',
            'status_message' => 'QRIS transaction is created',
            'transaction_id' => 'midtrans-customer-txn',
            'order_id' => $order->code.'-01',
            'gross_amount' => '25000.00',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'actions' => [
                [
                    'name' => 'generate-qr-code',
                    'method' => 'GET',
                    'url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-customer-txn/qr-code',
                ],
            ],
        ], 201),
    ]);

    $payment = $this->withHeaders([
        'Idempotency-Key' => 'qr-customer-qris-1',
        'X-Qr-Session' => $order->qr_session_token,
    ])
        ->postJson('/api/qr/'.$this->table->qr_token.'/payments/qris')
        ->assertCreated()
        ->assertJsonPath('data.order.payment_status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.payment.status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.payment.method', 'qris');

    $paymentId = (int) $payment->json('data.payment.id');

    $this->getJson('/api/qr/'.$this->table->qr_token.'/payments/'.$paymentId)
        ->assertOk()
        ->assertJsonPath('data.order_id', $order->id)
        ->assertJsonPath('data.payment.id', $paymentId)
        ->assertJsonPath('data.payment.status', PaymentStatus::Pending->value);

    $this->getJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertOk()
        ->assertJsonPath('data.latest_payment.id', $paymentId);

    expect($payment->json('data.payment'))->not->toHaveKey('recorded_by')
        ->and($payment->json('data.payment'))->not->toHaveKey('notes')
        ->and($payment->json('data.payment'))->not->toHaveKey('reference');

    $otherTable = DiningTable::factory()->for($this->outlet)->create();
    $otherOrder = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $otherTable->id,
    ]);
    $otherPayment = Payment::factory()->for($otherOrder)->create();

    $this->getJson('/api/qr/'.$this->table->qr_token.'/payments/'.$otherPayment->id)
        ->assertNotFound();
});

it('resolves an active session through any table token in the same group', function () {
    $group = TableGroup::factory()->create(['outlet_id' => $this->outlet->id]);

    $this->table->update([
        'table_group_id' => $group->id,
        'status' => DiningTableStatus::Occupied,
    ]);

    $secondTable = DiningTable::factory()->for($this->outlet)->create([
        'table_group_id' => $group->id,
        'status' => DiningTableStatus::Occupied,
    ]);

    $order = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'table_group_id' => $group->id,
    ]);

    $this->getJson('/api/qr/'.$secondTable->qr_token.'/session')
        ->assertOk()
        ->assertJsonPath('data.table.id', $secondTable->id)
        ->assertJsonPath('data.session.id', $order->id);
});

it('isolates stale QR sessions and supports explicit staff table QR rotation', function () {
    $first = $this->postJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertCreated();
    $staleToken = (string) $first->json('data.session.session_token');
    $firstOrder = Order::query()->latest('id')->firstOrFail();

    // Missing X-Qr-Session or mismatched X-Qr-Session cannot mutate active order.
    $this->withHeader('Idempotency-Key', 'qr-missing-session')
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders/items', [
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 1]],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'qr_session_required');

    // Close the first session and open a fresh session on the same table.
    $firstOrder->forceFill(['status' => OrderStatus::Paid, 'closed_at' => now()])->save();
    $this->table->refresh()->forceFill(['status' => DiningTableStatus::Available])->save();

    $second = $this->postJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertCreated();
    $activeToken = (string) $second->json('data.session.session_token');

    expect($activeToken)->not->toBe('')
        ->and($activeToken)->not->toBe($staleToken);

    $this->withHeader('X-Qr-Session', $staleToken)
        ->getJson('/api/qr/'.$this->table->qr_token.'/session')
        ->assertStatus(409)
        ->assertJsonPath('code', 'qr_session_mismatch');

    $this->withHeaders([
        'Idempotency-Key' => 'qr-stale-add-items',
        'X-Qr-Session' => $staleToken,
    ])
        ->postJson('/api/qr/'.$this->table->qr_token.'/orders/items', [
            'items' => [['menu_id' => $this->menu->id, 'quantity' => 1]],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'qr_session_mismatch');

    $this->withHeaders([
        'Idempotency-Key' => 'qr-stale-qris',
        'X-Qr-Session' => $staleToken,
    ])
        ->postJson('/api/qr/'.$this->table->qr_token.'/payments/qris')
        ->assertStatus(409)
        ->assertJsonPath('code', 'qr_session_mismatch');

    // Staff manually rotating table QR invalidates previous printed token immediately.
    $admin = User::factory()->create(['outlet_id' => $this->outlet->id]);
    app(RoleSeeder::class)->run();
    $admin->assignRole(Role::Admin->value);
    $adminToken = outletTokenFor($admin, $this->outlet);
    $oldQr = $this->table->qr_token;

    $rotated = withBearerToken($this, $adminToken)
        ->postJson('/api/tables/'.$this->table->id.'/qr/rotate')
        ->assertOk()
        ->assertJsonPath('data.table.id', $this->table->id);

    $newQr = (string) $this->table->fresh()?->qr_token;
    expect($newQr)->not->toBe($oldQr)
        ->and((string) $rotated->json('data.qr.payload'))->toContain($newQr);

    $this->getJson('/api/qr/'.$oldQr.'/session')->assertNotFound();
    $this->withHeader('X-Qr-Session', $activeToken)
        ->getJson('/api/qr/'.$newQr.'/session')
        ->assertOk();
});

<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\ServiceRequest;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);
});

it('force closes an unpaid stuck session, cancels pending payment, and records an audit trail ([11.20])', function () {
    config([
        'payment.default' => 'midtrans',
        'payment.gateways.midtrans.server_key' => 'server-key',
        'payment.gateways.midtrans.base_url' => 'https://api.sandbox.midtrans.com',
        'payment.gateways.midtrans.timeout' => 5,
    ]);

    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $order = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->served()
        ->create([
            'subtotal' => 75_000,
            'discount_amount' => 0,
            'total_amount' => 75_000,
            'payment_status' => PaymentStatus::Pending,
        ]);

    $payment = Payment::factory()->for($order)->create([
        'provider_order_id' => $order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-force-close',
            'gross_amount' => '75000.00',
            'transaction_status' => 'pending',
            'fraud_status' => 'accept',
        ]),
        'api.sandbox.midtrans.com/v2/*/cancel' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-force-close',
            'gross_amount' => '75000.00',
            'transaction_status' => 'cancel',
            'fraud_status' => 'accept',
        ]),
    ]);

    $serviceRequest = ServiceRequest::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->create([
            'order_id' => $order->id,
            'type' => ServiceRequestType::RequestBill,
        ]);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/force-close', [
            'reason' => 'Meja macet setelah QRIS kedaluwarsa',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'supervisor_pin_required');

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'tables.close');

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/force-close', [
            'reason' => 'Meja macet setelah QRIS kedaluwarsa',
            'step_up_token' => $stepUpToken,
        ]);

    $response->assertOk()
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.outcome', 'cancelled')
        ->assertJsonPath('data.pending_payments_failed', 1)
        ->assertJsonPath('data.cancelled_service_requests', 1)
        ->assertJsonPath('data.session.status', OrderStatus::Cancelled->value)
        ->assertJsonPath('data.audit_log_id', fn ($id): bool => is_int($id) && $id > 0);

    $order->refresh();
    $payment->refresh();
    $serviceRequest->refresh();

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Available)
        ->and($table->fresh()?->activeOrder()->exists())->toBeFalse()
        ->and($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->closed_by)->toBe($this->kasir->id)
        ->and($order->closed_at)->not->toBeNull()
        ->and($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->failure_reason)->toBe('cancel')
        ->and($payment->failed_at)->not->toBeNull()
        ->and($serviceRequest->status)->toBe(ServiceRequestStatus::Cancelled)
        ->and($serviceRequest->handled_by)->toBe($this->kasir->id)
        ->and($serviceRequest->resolution_notes)->toBe('Meja macet setelah QRIS kedaluwarsa');

    $activity = Activity::query()
        ->where('log_name', 'sensitive_action')
        ->where('properties->action_type', 'force_close_table')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($this->kasir->id)
        ->and($activity->subject_id)->toBe($table->id)
        ->and($activity->properties['reason'])->toBe('Meja macet setelah QRIS kedaluwarsa')
        ->and($activity->properties['outcome'])->toBe('cancelled')
        ->and($activity->properties['pending_payments_failed'])->toBe(1);
});

it('closes a paid stuck session normally with force close ([11.20])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Paid,
    ]);

    $order = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->served()
        ->create([
            'subtotal' => 50_000,
            'discount_amount' => 0,
            'total_amount' => 50_000,
            'payment_status' => PaymentStatus::Paid,
        ]);

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'tables.close');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/force-close', [
            'reason' => 'Kasir lupa menutup sesi',
            'step_up_token' => $stepUpToken,
        ])
        ->assertOk()
        ->assertJsonPath('data.outcome', 'closed')
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.session.status', OrderStatus::Paid->value);

    expect($order->fresh()?->status)->toBe(OrderStatus::Paid)
        ->and($order->fresh()?->closed_at)->not->toBeNull()
        ->and($table->fresh()?->status)->toBe(DiningTableStatus::Available);
});

it('releases a stale table without an active session ([11.20])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'tables.close');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/force-close', [
            'reason' => 'Status meja tertinggal',
            'step_up_token' => $stepUpToken,
        ])
        ->assertOk()
        ->assertJsonPath('data.outcome', 'released')
        ->assertJsonPath('data.session', null)
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value);

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Available);
});

it('validates force close permissions, reason, and outlet scope ([11.20])', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
    ]);

    Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->newOrder()
        ->create();

    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$table->id.'/force-close', [
            'reason' => 'Coba tutup paksa',
        ])
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/force-close', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$otherTable->id.'/force-close', [
            'reason' => 'Meja outlet lain',
        ])
        ->assertNotFound();

    expect($table->fresh()?->status)->toBe(DiningTableStatus::Occupied);
});

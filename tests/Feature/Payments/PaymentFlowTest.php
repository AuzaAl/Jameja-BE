<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Events\CashierPaymentReceived;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\TableGroup;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    config([
        'payment.default' => 'midtrans',
        'payment.gateways.midtrans.server_key' => 'server-key',
        'payment.gateways.midtrans.base_url' => 'https://api.sandbox.midtrans.com',
        'payment.gateways.midtrans.qris_expiry_minutes' => 15,
        'payment.gateways.midtrans.timeout' => 5,
    ]);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    $this->admin = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $this->order = Order::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->served()
        ->create([
            'subtotal' => 75_000,
            'discount_amount' => 0,
            'total_amount' => 75_000,
            'payment_status' => PaymentStatus::Unpaid,
        ]);
});

it('creates a reusable dynamic QRIS payment through Midtrans ([10.1], [10.2])', function () {
    Http::fake([
        'api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '201',
            'status_message' => 'QRIS transaction is created',
            'transaction_id' => 'midtrans-txn-1',
            'order_id' => $this->order->code.'-01',
            'gross_amount' => '75000.00',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'actions' => [
                [
                    'name' => 'generate-qr-code',
                    'method' => 'GET',
                    'url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-1/qr-code',
                ],
            ],
        ], 201),
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-flow-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris');

    $response->assertCreated()
        ->assertJsonPath('data.payment.status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.payment.method', 'qris')
        ->assertJsonPath('data.payment.amount', 75_000)
        ->assertJsonPath('data.payment.qr_url', 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-1/qr-code');

    $payment = Payment::query()->firstOrFail();

    expect($payment->provider)->toBe('midtrans')
        ->and($payment->provider_order_id)->toBe($this->order->code.'-01')
        ->and($payment->amount)->toBe(75_000)
        ->and($payment->qr_url)->not->toBeNull()
        ->and($payment->expires_at)->not->toBeNull()
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Pending);

    $replay = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-flow-2')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris');

    $replay->assertCreated()
        ->assertJsonPath('data.payment.id', $payment->id);

    expect(Payment::query()->count())->toBe(1);

    Http::assertSent(function ($request) use ($payment): bool {
        return $request->url() === 'https://api.sandbox.midtrans.com/v2/charge'
            && $request['payment_type'] === 'qris'
            && $request['transaction_details']['order_id'] === $payment->provider_order_id
            && $request['transaction_details']['gross_amount'] === 75_000;
    });
});

it('enforces payment permissions and outlet scoping ([10.2])', function () {
    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $otherOrder = Order::factory()
        ->for($this->otherOutlet)
        ->for($otherTable, 'diningTable')
        ->served()
        ->create(['total_amount' => 50_000]);

    withBearerToken($this, $this->waiterToken)
        ->withHeader('Idempotency-Key', 'qris-scope-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-scope-2')
        ->postJson('/api/orders/'.$otherOrder->id.'/payments/qris')
        ->assertNotFound();

    expect(Payment::query()->count())->toBe(0);
});

it('returns the latest payment status for an order ([10.5])', function () {
    $older = Payment::factory()->for($this->order)->failed()->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
    ]);

    $latest = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-02',
        'amount' => 75_000,
    ]);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders/'.$this->order->id.'/payments')
        ->assertOk()
        ->assertJsonPath('data.order_id', $this->order->id)
        ->assertJsonPath('data.payment_status', PaymentStatus::Unpaid->value)
        ->assertJsonPath('data.latest_payment.id', $latest->id)
        ->assertJsonPath('data.payments.0.id', $latest->id)
        ->assertJsonPath('data.payments.1.id', $older->id);
});

it('reconciles and cancels an expired QRIS before creating a replacement ([10.5])', function () {
    $expired = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-old',
        'amount' => 75_000,
        'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-old/qr-code',
        'expires_at' => now()->subMinute(),
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '200',
            'order_id' => $expired->provider_order_id,
            'transaction_id' => 'midtrans-txn-old',
            'gross_amount' => '75000.00',
            'transaction_status' => 'pending',
            'fraud_status' => 'accept',
        ]),
        'api.sandbox.midtrans.com/v2/*/cancel' => Http::response([
            'status_code' => '200',
            'order_id' => $expired->provider_order_id,
            'transaction_id' => 'midtrans-txn-old',
            'gross_amount' => '75000.00',
            'transaction_status' => 'cancel',
            'fraud_status' => 'accept',
        ]),
        'api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '201',
            'transaction_id' => 'midtrans-txn-new',
            'order_id' => $this->order->code.'-02',
            'gross_amount' => '75000.00',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'actions' => [
                ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-new/qr-code'],
            ],
        ], 201),
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-replace-expired-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertCreated()
        ->assertJsonPath('data.payment.status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.payment.qr_url', 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-new/qr-code');

    $replacement = Payment::query()->latest('id')->firstOrFail();

    expect(Payment::query()->count())->toBe(2)
        ->and($expired->fresh()?->status)->toBe(PaymentStatus::Failed)
        ->and($expired->fresh()?->failure_reason)->toBe('cancel')
        ->and($replacement->id)->not->toBe($expired->id)
        ->and($replacement->provider_order_id)->toBe($this->order->code.'-02')
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Pending);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/status'));
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/cancel'));
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v2/charge'));
});

it('does not replace an expired QRIS that has already been paid ([10.5])', function () {
    $expired = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-paid/qr-code',
        'expires_at' => now()->subMinute(),
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '200',
            'order_id' => $expired->provider_order_id,
            'transaction_id' => 'midtrans-txn-paid',
            'gross_amount' => '75000.00',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'settlement_time' => '2026-11-04 10:01:00',
        ]),
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-replace-expired-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertStatus(409);

    expect(Payment::query()->count())->toBe(1)
        ->and($expired->fresh()?->status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);

    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/cancel') || str_ends_with($request->url(), '/v2/charge'));
});

it('fails closed when an expired QRIS cannot be reconciled ([10.5])', function () {
    $expired = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-old/qr-code',
        'expires_at' => now()->subMinute(),
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '500',
            'status_message' => 'Internal error',
        ], 500),
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-replace-expired-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertStatus(502)
        ->assertJsonPath('code', 'payment_gateway_error');

    expect(Payment::query()->count())->toBe(1)
        ->and($expired->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Pending);

    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/v2/charge'));
});

it('cancels a pending QRIS before cancelling the order ([10.5])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-cancel',
        'amount' => 75_000,
        'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-cancel/qr-code',
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-cancel',
            'gross_amount' => '75000.00',
            'transaction_status' => 'pending',
            'fraud_status' => 'accept',
        ]),
        'api.sandbox.midtrans.com/v2/*/cancel' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-cancel',
            'gross_amount' => '75000.00',
            'transaction_status' => 'cancel',
            'fraud_status' => 'accept',
        ]),
    ]);

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'orders.cancel');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$this->order->id.'/cancel', [
            'reason' => 'Tamu membatalkan pesanan',
            'step_up_token' => $stepUpToken,
        ])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Cancelled->value);

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Failed)
        ->and($payment->fresh()?->failure_reason)->toBe('cancel')
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Failed)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Available);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/cancel'));
});

it('blocks order cancellation when the pending QRIS cannot be cancelled ([10.5])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-cancel',
        'amount' => 75_000,
        'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-cancel/qr-code',
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-cancel',
            'gross_amount' => '75000.00',
            'transaction_status' => 'pending',
            'fraud_status' => 'accept',
        ]),
        'api.sandbox.midtrans.com/v2/*/cancel' => Http::response([
            'status_code' => '500',
            'status_message' => 'Gateway unavailable',
        ], 500),
    ]);

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'orders.cancel');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$this->order->id.'/cancel', [
            'reason' => 'Tamu membatalkan pesanan',
            'step_up_token' => $stepUpToken,
        ])
        ->assertStatus(502)
        ->assertJsonPath('code', 'payment_gateway_error');

    expect($this->order->fresh()?->status)->toBe(OrderStatus::Served)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Pending)
        ->and($payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Payment);
});

it('blocks order cancellation when reconciliation reveals the QRIS was paid ([10.5])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'qr_url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-txn-paid/qr-code',
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/status' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-paid',
            'gross_amount' => '75000.00',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'settlement_time' => '2026-11-04 10:01:00',
        ]),
    ]);

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'orders.cancel');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$this->order->id.'/cancel', [
            'reason' => 'Tamu membatalkan pesanan',
            'step_up_token' => $stepUpToken,
        ])
        ->assertStatus(409);

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->status)->toBe(OrderStatus::Served)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);
});

it('refunds a paid order fully through Midtrans and records the audit trail', function () {
    $payment = Payment::factory()->for($this->order)->paid()->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-paid',
        'amount' => 75_000,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/refund' => Http::response([
            'status_code' => '200',
            'status_message' => 'Success, refund request is approved',
            'transaction_id' => 'midtrans-txn-paid',
            'order_id' => $payment->provider_order_id,
            'gross_amount' => '75000.00',
            'transaction_status' => 'refund',
            'refund_chargeback_id' => 123,
            'refund_amount' => '75000.00',
        ]),
    ]);

    withBearerToken($this, $this->adminToken)
        ->withHeader('Idempotency-Key', 'refund-flow-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/refund', [
            'reason' => 'Pelanggan membatalkan setelah pembayaran',
        ])
        ->assertOk()
        ->assertJsonPath('data.payment.status', PaymentStatus::Refunded->value)
        ->assertJsonPath('data.payment.refund_reason', 'Pelanggan membatalkan setelah pembayaran')
        ->assertJsonPath('data.order.payment_status', PaymentStatus::Refunded->value)
        ->assertJsonPath('data.audit_log_id', fn ($id): bool => is_int($id) && $id > 0);

    $payment->refresh();

    expect($payment->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->refunded_at)->not->toBeNull()
        ->and($payment->refund_reason)->toBe('Pelanggan membatalkan setelah pembayaran')
        ->and($payment->provider_refund_id)->toBe('123')
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Refunded);

    $activity = Activity::query()
        ->where('log_name', 'sensitive_action')
        ->where('properties->action_type', 'refund')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($this->admin->id)
        ->and($activity->properties['payment_id'])->toBe($payment->id)
        ->and($activity->properties['amount'])->toBe(75_000);

    Http::assertSent(function ($request) use ($payment): bool {
        return $request->url() === 'https://api.sandbox.midtrans.com/v2/'.$payment->provider_order_id.'/refund'
            && $request['refund_key'] === 'RF-'.$payment->id
            && $request['amount'] === 75_000
            && $request['reason'] === 'Pelanggan membatalkan setelah pembayaran';
    });
});

it('allows an order to be cancelled after a full refund', function () {
    Payment::factory()->for($this->order)->refunded()->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-paid',
        'amount' => 75_000,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Refunded])->save();

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/orders/'.$this->order->id.'/cancel', ['reason' => 'Pesanan direfund penuh'])
        ->assertOk()
        ->assertJsonPath('data.order.status', OrderStatus::Cancelled->value);

    expect($this->order->fresh()?->status)->toBe(OrderStatus::Cancelled)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Refunded)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Available);
});

it('blocks refunds unless the order is paid and the user has refund permission', function () {
    Http::fake();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'refund-deny-kasir')
        ->postJson('/api/orders/'.$this->order->id.'/payments/refund', ['reason' => 'Salah input'])
        ->assertForbidden();

    withBearerToken($this, $this->adminToken)
        ->withHeader('Idempotency-Key', 'refund-unpaid-order')
        ->postJson('/api/orders/'.$this->order->id.'/payments/refund', ['reason' => 'Salah input'])
        ->assertStatus(409);

    Http::assertNothingSent();
});

it('fails closed when Midtrans does not confirm the refund', function () {
    $payment = Payment::factory()->for($this->order)->paid()->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-paid',
        'amount' => 75_000,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    Http::fake([
        'api.sandbox.midtrans.com/v2/*/refund' => Http::response([
            'status_code' => '200',
            'order_id' => $payment->provider_order_id,
            'transaction_id' => 'midtrans-txn-paid',
            'gross_amount' => '75000.00',
            'transaction_status' => 'pending',
        ]),
    ]);

    withBearerToken($this, $this->adminToken)
        ->withHeader('Idempotency-Key', 'refund-flow-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/refund', ['reason' => 'Salah input'])
        ->assertStatus(502)
        ->assertJsonPath('code', 'payment_gateway_error');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()?->refunded_at)->toBeNull()
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid);
});

it('marks a failed QRIS creation as failed without ending the table session ([10.5])', function () {
    Http::fake([
        'api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '406',
            'status_message' => 'Order ID has been used.',
        ], 406),
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-replace-expired-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertStatus(502)
        ->assertJsonPath('code', 'payment_gateway_error');

    $payment = Payment::query()->firstOrFail();

    expect($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->failed_at)->not->toBeNull()
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Failed)
        ->and($this->order->fresh()?->status)->toBe(OrderStatus::Served)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Payment)
        ->and($this->table->fresh()?->activeOrder()->exists())->toBeTrue();
});

it('accepts a signed settlement callback as the only source of PAID ([10.3], [10.5])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $payload = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'midtrans-txn-1',
    );

    $response = $this->postJson('/api/webhooks/payment', $payload);

    $response->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.duplicate', false)
        ->assertJsonPath('data.changed', true);

    $payment->refresh();
    $order = $this->order->fresh();

    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->provider_transaction_id)->toBe('midtrans-txn-1')
        ->and($payment->paid_at)->not->toBeNull()
        ->and($order?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order?->status)->toBe(OrderStatus::Served)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid)
        ->and($this->table->fresh()?->activeOrder()->exists())->toBeTrue();

    $replay = $this->postJson('/api/webhooks/payment', $payload);

    $replay->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.duplicate', true)
        ->assertJsonPath('data.changed', false);

    expect(Payment::query()->count())->toBe(1)
        ->and(DB::table('payment_webhook_events')->count())->toBe(1);
});

it('marks every table in an active group as paid after settlement ([11.19])', function () {
    $group = TableGroup::factory()->for($this->outlet)->create();
    $otherTable = DiningTable::factory()->for($this->outlet)->create([
        'table_group_id' => $group->id,
        'status' => DiningTableStatus::Payment,
    ]);

    $this->table->forceFill([
        'table_group_id' => $group->id,
        'status' => DiningTableStatus::Payment,
    ])->save();

    $this->order->forceFill(['table_group_id' => $group->id])->save();

    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $payload = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'midtrans-txn-group',
    );

    $this->postJson('/api/webhooks/payment', $payload)->assertOk();

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid)
        ->and($otherTable->fresh()?->status)->toBe(DiningTableStatus::Paid);
});

it('keeps the table paid when the kitchen advances a settled order ([11.19])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $payload = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'midtrans-txn-advance',
    );

    $this->postJson('/api/webhooks/payment', $payload)->assertOk();

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);

    $this->order->forceFill(['status' => OrderStatus::New])->save();

    withBearerToken($this, $this->kasirToken)
        ->patchJson('/api/orders/'.$this->order->id.'/status', [
            'status' => OrderStatus::Preparing->value,
        ])
        ->assertOk();

    expect($this->order->fresh()?->status)->toBe(OrderStatus::Preparing)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);
});

it('notifies the cashier once after a customer completes QRIS payment ([10.14])', function () {
    Event::fake([CashierPaymentReceived::class]);

    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $pending = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'pending',
        providerTransactionId: 'midtrans-txn-1',
    );

    $this->postJson('/api/webhooks/payment', $pending)->assertOk();

    Event::assertNotDispatched(CashierPaymentReceived::class);

    $settlement = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'midtrans-txn-1',
    );

    $this->postJson('/api/webhooks/payment', $settlement)
        ->assertOk()
        ->assertJsonPath('data.changed', true);

    Event::assertDispatchedTimes(CashierPaymentReceived::class, 1);
    Event::assertDispatched(
        CashierPaymentReceived::class,
        fn (CashierPaymentReceived $event): bool => $event->order->is($this->order)
            && $event->payment->is($payment)
            && $event->broadcastAs() === 'cashier.payment.received'
            && $event->broadcastWith()['table']['id'] === $this->table->id
            && $event->broadcastWith()['payment']['amount'] === 75_000,
    );

    $this->postJson('/api/webhooks/payment', $settlement)
        ->assertOk()
        ->assertJsonPath('data.duplicate', true);

    Event::assertDispatchedTimes(CashierPaymentReceived::class, 1);
});

it('closes the table only after verified payment and returns it to available ([10.12])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $payload = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'midtrans-txn-1',
    );

    $this->postJson('/api/webhooks/payment', $payload)->assertOk();

    expect($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$this->table->id.'/close', ['reason' => 'Pembayaran QRIS lunas'])
        ->assertOk()
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.session.status', OrderStatus::Paid->value);

    expect($this->order->fresh()?->status)->toBe(OrderStatus::Paid)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->closed_at)->not->toBeNull()
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Available)
        ->and($this->table->fresh()?->activeOrder()->exists())->toBeFalse();
});

it('records a failed callback idempotently and keeps the table active ([10.4], [10.5])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $payload = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'expire',
        providerTransactionId: 'midtrans-txn-expired',
    );

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Failed->value)
        ->assertJsonPath('data.changed', true);

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Failed->value)
        ->assertJsonPath('data.duplicate', true);

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Failed)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Failed)
        ->and($this->order->fresh()?->status)->toBe(OrderStatus::Served)
        ->and($this->table->fresh()?->activeOrder()->exists())->toBeTrue()
        ->and(DB::table('payment_webhook_events')->count())->toBe(1);
});

it('never downgrades a paid payment from a late failure callback ([10.4])', function () {
    $payment = Payment::factory()->for($this->order)->paid()->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-1',
        'amount' => 75_000,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    $payload = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'expire',
        providerTransactionId: 'midtrans-txn-1',
    );

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.changed', false);

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);
});

it('rejects invalid signatures and mismatched amounts before changing payment state ([10.3], [10.4])', function () {
    $payment = Payment::factory()->for($this->order)->create([
        'provider_order_id' => $this->order->code.'-01',
        'amount' => 75_000,
        'status' => PaymentStatus::Pending,
    ]);

    $this->order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

    $invalidSignature = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
        signature: hash('sha512', 'wrong-signature'),
    );

    $this->postJson('/api/webhooks/payment', $invalidSignature)
        ->assertStatus(401)
        ->assertJsonPath('code', 'invalid_payment_notification');

    $mismatchedAmount = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '1.00',
        transactionStatus: 'settlement',
    );

    $this->postJson('/api/webhooks/payment', $mismatchedAmount)
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_payment_notification');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Pending)
        ->and(DB::table('payment_webhook_events')->count())->toBe(0);
});

it('acknowledges an unknown provider order without creating records ([10.4])', function () {
    $payload = midtransWebhookPayload(
        providerOrderId: 'UNKNOWN-ORDER-01',
        grossAmount: '75000.00',
        transactionStatus: 'settlement',
    );

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertOk()
        ->assertJsonPath('data', null);

    expect(Payment::query()->count())->toBe(0)
        ->and(DB::table('payment_webhook_events')->count())->toBe(0);
});

it('requires Idempotency-Key on payment creation and refund endpoints', function () {
    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency_key_required');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 75_000,
            'method' => 'cash',
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency_key_required');

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/orders/'.$this->order->id.'/payments/refund', ['reason' => 'Test'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency_key_required');
});

it('handles Midtrans partial_refund notifications without marking full amount refunded', function () {
    $payment = Payment::factory()->for($this->order)->paid()->create([
        'provider_order_id' => $this->order->code.'-01',
        'provider_transaction_id' => 'midtrans-txn-partial',
        'amount' => 75_000,
    ]);

    $this->order->forceFill([
        'payment_status' => PaymentStatus::Paid,
        'paid_amount' => 75_000,
    ])->save();
    $this->table->forceFill(['status' => DiningTableStatus::Paid])->save();

    $missingRefundAmount = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'partial_refund',
        providerTransactionId: 'midtrans-txn-partial',
    );

    $this->postJson('/api/webhooks/payment', $missingRefundAmount)
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_payment_notification');

    $firstPartial = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'partial_refund',
        providerTransactionId: 'midtrans-txn-partial',
    );
    $firstPartial['refund_amount'] = '25000.00';

    $this->postJson('/api/webhooks/payment', $firstPartial)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::PartiallyPaid->value)
        ->assertJsonPath('data.changed', true);

    expect($payment->fresh()?->status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($payment->fresh()?->refunded_amount)->toBe(25_000)
        ->and($this->order->fresh()?->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($this->order->fresh()?->paid_amount)->toBe(50_000)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Payment);

    $secondPartial = midtransWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '75000.00',
        transactionStatus: 'partial_refund',
        providerTransactionId: 'midtrans-txn-partial',
    );
    $secondPartial['refund_amount'] = '45000.00';

    $this->postJson('/api/webhooks/payment', $secondPartial)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::PartiallyPaid->value)
        ->assertJsonPath('data.changed', true);

    expect($payment->fresh()?->refunded_amount)->toBe(45_000)
        ->and($this->order->fresh()?->paid_amount)->toBe(30_000);

    $report = withBearerToken($this, $this->adminToken)
        ->getJson('/api/reports/sales?from='.now()->toDateString().'&to='.now()->toDateString())
        ->assertOk();

    expect($report->json('data.summary.gross_sales'))->toBe(75_000)
        ->and($report->json('data.summary.total_refunds'))->toBe(45_000)
        ->and($report->json('data.summary.net_sales'))->toBe(30_000);
});

/**
 * @return array<string, mixed>
 */
function midtransWebhookPayload(
    string $providerOrderId,
    string $grossAmount,
    string $transactionStatus,
    string $providerTransactionId = 'midtrans-txn-1',
    string $statusCode = '200',
    ?string $signature = null,
): array {
    return [
        'order_id' => $providerOrderId,
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'signature_key' => $signature ?? hash(
            'sha512',
            $providerOrderId.$statusCode.$grossAmount.'server-key',
        ),
        'transaction_id' => $providerTransactionId,
        'transaction_status' => $transactionStatus,
        'transaction_time' => '2026-11-04 10:00:00',
        'settlement_time' => $transactionStatus === 'settlement' ? '2026-11-04 10:01:00' : null,
        'payment_type' => 'qris',
        'fraud_status' => 'accept',
    ];
}

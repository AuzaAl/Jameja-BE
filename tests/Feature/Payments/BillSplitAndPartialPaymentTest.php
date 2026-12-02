<?php

use App\Enums\DiningTableStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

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

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Payment,
    ]);

    $this->order = Order::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->served()
        ->create([
            'subtotal' => 100_000,
            'discount_amount' => 0,
            'total_amount' => 110_000,
            'payment_status' => PaymentStatus::Unpaid,
        ]);
});

it('splits the bill by item and distributes taxes proportionally ([11.6])', function () {
    $food = OrderItem::factory()->for($this->order)->create([
        'menu_id' => null,
        'menu_name' => 'Nasi Goreng',
        'unit_price' => 30_000,
        'quantity' => 2,
        'line_total' => 60_000,
        'station' => Station::Kitchen,
    ]);

    $drink = OrderItem::factory()->for($this->order)->create([
        'menu_id' => null,
        'menu_name' => 'Es Teh',
        'unit_price' => 40_000,
        'quantity' => 1,
        'line_total' => 40_000,
        'station' => Station::Bar,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-item-create-1')
        ->postJson('/api/orders/'.$this->order->id.'/bill-splits', [
            'type' => 'item',
            'splits' => [
                [
                    'label' => 'Budi',
                    'items' => [
                        ['order_item_id' => $food->id, 'quantity' => 2],
                    ],
                ],
                [
                    'label' => 'Sari',
                    'items' => [
                        ['order_item_id' => $drink->id, 'quantity' => 1],
                    ],
                ],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.splits_count', 2)
        ->assertJsonPath('data.allocated_total', 110_000)
        ->assertJsonPath('data.splits.0.amount', 66_000)
        ->assertJsonPath('data.splits.0.remaining_amount', 66_000)
        ->assertJsonPath('data.splits.1.amount', 44_000)
        ->assertJsonPath('data.splits.0.items.0.quantity', 2)
        ->assertJsonPath('data.splits.0.items.0.amount', 60_000);

    expect($this->order->billSplits()->sum('amount'))->toBe(110_000)
        ->and($this->order->billSplits()->with('items')->get()
            ->flatMap(fn ($split) => $split->items)
            ->sum('amount'))->toBe(100_000);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/orders/'.$this->order->id.'/bill-splits')
        ->assertOk()
        ->assertJsonPath('data.has_splits', true)
        ->assertJsonPath('data.splits_count', 2);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-item-delete-1')
        ->deleteJson('/api/orders/'.$this->order->id.'/bill-splits')
        ->assertOk();

    expect($this->order->billSplits()->count())->toBe(0);
});

it('splits the bill equally per person and assigns rounding remainders ([11.6])', function () {
    $this->order->forceFill([
        'subtotal' => 100_000,
        'total_amount' => 100_000,
    ])->save();

    $response = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-item-create-1')
        ->postJson('/api/orders/'.$this->order->id.'/bill-splits', [
            'type' => 'person',
            'person_count' => 3,
            'labels' => ['Ayu', 'Bima', 'Citra'],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.allocated_total', 100_000)
        ->assertJsonPath('data.splits_count', 3);

    $amounts = collect($response->json('data.splits'))
        ->pluck('amount')
        ->sort()
        ->values()
        ->all();

    expect($amounts)->toBe([33_333, 33_333, 33_334])
        ->and($this->order->billSplits()->sum('amount'))->toBe(100_000);
});

it('records manual partial payments and tracks the remaining amount ([11.8])', function () {
    $partial = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'manual-partial-1')
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 40_000,
            'method' => 'cash',
            'reference' => 'CASH-001',
            'notes' => 'DP tunai',
        ]);

    $partial->assertCreated()
        ->assertJsonPath('data.order.payment_status', PaymentStatus::PartiallyPaid->value)
        ->assertJsonPath('data.order.paid_amount', 40_000)
        ->assertJsonPath('data.order.remaining_amount', 70_000)
        ->assertJsonPath('data.payment.provider', 'manual')
        ->assertJsonPath('data.payment.method', 'cash')
        ->assertJsonPath('data.payment.status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.payment.bill_split_id', null)
        ->assertJsonPath('data.payment.recorded_by', $this->kasir->id);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'manual-partial-overpay')
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 80_000,
            'method' => 'cash',
        ])
        ->assertStatus(422);

    $remaining = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'manual-partial-2')
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 70_000,
            'method' => 'card',
        ]);

    $remaining->assertCreated()
        ->assertJsonPath('data.order.payment_status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.order.paid_amount', 110_000)
        ->assertJsonPath('data.order.remaining_amount', 0);

    expect($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->paid_amount)->toBe(110_000)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid)
        ->and(Payment::query()->where('provider', 'manual')->count())->toBe(2);
});

it('pays split bills with manual cash and QRIS until the order is fully paid ([11.6], [11.8])', function () {
    $splitResponse = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-person-create-2')
        ->postJson('/api/orders/'.$this->order->id.'/bill-splits', [
            'type' => 'person',
            'person_count' => 2,
            'labels' => ['Budi', 'Sari'],
        ]);

    $splitResponse->assertCreated()
        ->assertJsonPath('data.splits.0.amount', 55_000)
        ->assertJsonPath('data.splits.1.amount', 55_000);

    $splits = collect($splitResponse->json('data.splits'));
    $firstSplitId = (int) $splits[0]['id'];
    $secondSplitId = (int) $splits[1]['id'];

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'manual-partial-overpay')
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 55_000,
            'method' => 'cash',
            'bill_split_id' => $firstSplitId,
        ])
        ->assertCreated()
        ->assertJsonPath('data.order.payment_status', PaymentStatus::PartiallyPaid->value)
        ->assertJsonPath('data.order.paid_amount', 55_000)
        ->assertJsonPath('data.payment.bill_split_id', $firstSplitId);

    expect($this->order->billSplits()->whereKey($firstSplitId)->value('paid_amount'))->toBe(55_000);

    Http::fake([
        'api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '201',
            'status_message' => 'QRIS transaction is created',
            'transaction_id' => 'midtrans-split-2',
            'order_id' => $this->order->code.'-02',
            'gross_amount' => '55000.00',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'actions' => [
                [
                    'name' => 'generate-qr-code',
                    'url' => 'https://api.sandbox.midtrans.com/v2/qris/midtrans-split-2/qr-code',
                ],
            ],
        ], 201),
    ]);

    $qris = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-split-second')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris', [
            'bill_split_id' => $secondSplitId,
        ]);

    $qris->assertCreated()
        ->assertJsonPath('data.payment.amount', 55_000)
        ->assertJsonPath('data.payment.bill_split_id', $secondSplitId);

    $payment = Payment::query()->latest('id')->firstOrFail();

    Http::assertSent(fn ($request): bool => $request['transaction_details']['gross_amount'] === 55_000);

    $this->postJson('/api/webhooks/payment', billSplitWebhookPayload(
        providerOrderId: $payment->provider_order_id,
        grossAmount: '55000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'midtrans-split-2',
    ))->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.changed', true);

    expect($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->order->fresh()?->paid_amount)->toBe(110_000)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid)
        ->and($this->order->billSplits()->whereKey($secondSplitId)->value('paid_amount'))->toBe(55_000);
});

it('requires a split and blocks overpayment or reshaping once split payments exist ([11.6], [11.8])', function () {
    $splitResponse = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-person-create-3')
        ->postJson('/api/orders/'.$this->order->id.'/bill-splits', [
            'type' => 'person',
            'person_count' => 2,
        ]);

    $splitResponse->assertCreated();

    $firstSplitId = (int) $splitResponse->json('data.splits.0.id');

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'qris-missing-split')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris')
        ->assertStatus(422);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'manual-overpay-split')
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 60_000,
            'method' => 'cash',
            'bill_split_id' => $firstSplitId,
        ])
        ->assertStatus(422);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'manual-valid-split')
        ->postJson('/api/orders/'.$this->order->id.'/payments/manual', [
            'amount' => 55_000,
            'method' => 'cash',
            'bill_split_id' => $firstSplitId,
        ])
        ->assertCreated();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-reshape-blocked')
        ->postJson('/api/orders/'.$this->order->id.'/bill-splits', [
            'type' => 'person',
            'person_count' => 3,
        ])
        ->assertStatus(409);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-delete-blocked')
        ->deleteJson('/api/orders/'.$this->order->id.'/bill-splits')
        ->assertStatus(409);
});

it('transitions order from paid back to partially_paid and table to payment when one split leg refunds', function () {
    $splitResponse = withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-refund-setup')
        ->postJson('/api/orders/'.$this->order->id.'/bill-splits', [
            'type' => 'person',
            'person_count' => 2,
            'labels' => ['Split A', 'Split B'],
        ])
        ->assertCreated();

    $splitA = (int) $splitResponse->json('data.splits.0.id');
    $splitB = (int) $splitResponse->json('data.splits.1.id');

    Http::fake([
        'api.sandbox.midtrans.com/v2/charge' => Http::sequence()
            ->push([
                'status_code' => '201',
                'transaction_id' => 'txn-split-a',
                'order_id' => $this->order->code.'-01',
                'gross_amount' => '55000.00',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
                'actions' => [['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/qris-a']],
            ], 201)
            ->push([
                'status_code' => '201',
                'transaction_id' => 'txn-split-b',
                'order_id' => $this->order->code.'-02',
                'gross_amount' => '55000.00',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
                'actions' => [['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/qris-b']],
            ], 201),
    ]);

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-refund-pay-a')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris', ['bill_split_id' => $splitA])
        ->assertCreated();
    $paymentA = Payment::query()->latest('id')->firstOrFail();

    $this->postJson('/api/webhooks/payment', billSplitWebhookPayload(
        providerOrderId: $paymentA->provider_order_id,
        grossAmount: '55000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'txn-split-a',
    ))->assertOk();

    withBearerToken($this, $this->kasirToken)
        ->withHeader('Idempotency-Key', 'split-refund-pay-b')
        ->postJson('/api/orders/'.$this->order->id.'/payments/qris', ['bill_split_id' => $splitB])
        ->assertCreated();
    $paymentB = Payment::query()->latest('id')->firstOrFail();

    $this->postJson('/api/webhooks/payment', billSplitWebhookPayload(
        providerOrderId: $paymentB->provider_order_id,
        grossAmount: '55000.00',
        transactionStatus: 'settlement',
        providerTransactionId: 'txn-split-b',
    ))->assertOk();

    expect($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Paid);

    $this->postJson('/api/webhooks/payment', billSplitWebhookPayload(
        providerOrderId: $paymentA->provider_order_id,
        grossAmount: '55000.00',
        transactionStatus: 'refund',
        providerTransactionId: 'txn-split-a',
    ))->assertOk();

    expect($this->order->fresh()?->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($this->order->fresh()?->paid_amount)->toBe(55_000)
        ->and($this->table->fresh()?->status)->toBe(DiningTableStatus::Payment)
        ->and($this->order->billSplits()->whereKey($splitA)->value('paid_amount'))->toBe(0)
        ->and($this->order->billSplits()->whereKey($splitB)->value('paid_amount'))->toBe(55_000);

    $this->postJson('/api/webhooks/payment', billSplitWebhookPayload(
        providerOrderId: $paymentB->provider_order_id,
        grossAmount: '55000.00',
        transactionStatus: 'refund',
        providerTransactionId: 'txn-split-b',
    ))->assertOk();

    expect($this->order->fresh()?->payment_status)->toBe(PaymentStatus::Refunded)
        ->and($this->order->fresh()?->paid_amount)->toBe(0);
});

/**
 * @return array<string, mixed>
 */
function billSplitWebhookPayload(
    string $providerOrderId,
    string $grossAmount,
    string $transactionStatus,
    string $providerTransactionId = 'midtrans-txn-1',
    string $statusCode = '200',
): array {
    return [
        'order_id' => $providerOrderId,
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'signature_key' => hash(
            'sha512',
            $providerOrderId.$statusCode.$grossAmount.'server-key',
        ),
        'transaction_id' => $providerTransactionId,
        'transaction_status' => $transactionStatus,
        'transaction_time' => '2026-11-06 10:00:00',
        'settlement_time' => $transactionStatus === 'settlement' ? '2026-11-06 10:01:00' : null,
        'payment_type' => 'qris',
        'fraud_status' => 'accept',
    ];
}

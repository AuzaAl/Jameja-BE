<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Events\ServiceRequestUpdated;
use App\Models\BillSplit;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\ServiceRequest;
use App\Models\TableGroup;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create(['is_active' => true]);
    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);
});

it('auto-completes pending request_bill when manual payment settles an order', function () {
    Event::fake([ServiceRequestUpdated::class]);

    $table = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'IND-01',
        'status' => DiningTableStatus::Payment,
    ]);
    $order = Order::factory()->for($this->outlet)->for($table, 'diningTable')->create([
        'status' => OrderStatus::Served,
        'payment_status' => PaymentStatus::Unpaid,
        'subtotal' => 80000,
        'total_amount' => 80000,
        'paid_amount' => 0,
    ]);
    $billRequest = ServiceRequest::query()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $table->id,
        'order_id' => $order->id,
        'type' => ServiceRequestType::RequestBill,
        'status' => ServiceRequestStatus::Pending,
        'notes' => 'Bayar tunai di kasir',
        'request_count' => 1,
    ]);

    $this->withToken($this->kasirToken)
        ->withHeader('Idempotency-Key', 'idem-manual-settle-01')
        ->postJson('/api/orders/'.$order->id.'/payments/manual', [
            'amount' => 80000,
            'method' => 'cash',
        ])
        ->assertCreated();

    expect($table->fresh()->status)->toBe(DiningTableStatus::Paid)
        ->and($billRequest->fresh()->status)->toBe(ServiceRequestStatus::Completed);

    Event::assertDispatched(ServiceRequestUpdated::class);

    // Rejects any new request_bill on an already-paid table (money/state guard).
    $this->postJson('/api/qr/'.$table->qr_token.'/request-bill', [
        'notes' => 'Refresh halaman bayar',
    ])->assertStatus(409);
});

it('keeps request_bill pending during partial split payment and completes it on final split', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'IND-02',
        'status' => DiningTableStatus::Payment,
    ]);
    $order = Order::factory()->for($this->outlet)->for($table, 'diningTable')->create([
        'status' => OrderStatus::Served,
        'payment_status' => PaymentStatus::Unpaid,
        'subtotal' => 100000,
        'total_amount' => 100000,
        'paid_amount' => 0,
    ]);
    $split1 = BillSplit::query()->create([
        'order_id' => $order->id,
        'type' => 'person',
        'label' => 'Orang 1',
        'amount' => 50000,
        'paid_amount' => 0,
        'sort_order' => 1,
    ]);
    $split2 = BillSplit::query()->create([
        'order_id' => $order->id,
        'type' => 'person',
        'label' => 'Orang 2',
        'amount' => 50000,
        'paid_amount' => 0,
        'sort_order' => 2,
    ]);
    $billRequest = ServiceRequest::query()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $table->id,
        'order_id' => $order->id,
        'type' => ServiceRequestType::RequestBill,
        'status' => ServiceRequestStatus::Pending,
        'request_count' => 1,
    ]);

    $this->withToken($this->kasirToken)
        ->withHeader('Idempotency-Key', 'idem-split-1')
        ->postJson('/api/orders/'.$order->id.'/payments/manual', [
            'amount' => 50000,
            'method' => 'cash',
            'bill_split_id' => $split1->id,
        ])
        ->assertCreated();

    // Still partially paid: must NOT complete request_bill or mark table paid/closable.
    expect($table->fresh()->status)->toBe(DiningTableStatus::Payment)
        ->and($billRequest->fresh()->status)->toBe(ServiceRequestStatus::Pending);

    $this->withToken($this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/close')
        ->assertStatus(409);

    $this->withToken($this->kasirToken)
        ->withHeader('Idempotency-Key', 'idem-split-2')
        ->postJson('/api/orders/'.$order->id.'/payments/manual', [
            'amount' => 50000,
            'method' => 'card',
            'bill_split_id' => $split2->id,
        ])
        ->assertCreated();

    expect($table->fresh()->status)->toBe(DiningTableStatus::Paid)
        ->and($billRequest->fresh()->status)->toBe(ServiceRequestStatus::Completed);
});

it('auto-completes pending request_bill across grouped tables when settled', function () {
    $group = TableGroup::query()->create([
        'outlet_id' => $this->outlet->id,
        'name' => 'Grup A',
        'status' => 'active',
    ]);
    $t1 = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'G-01',
        'table_group_id' => $group->id,
        'status' => DiningTableStatus::Payment,
    ]);
    $t2 = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'G-02',
        'table_group_id' => $group->id,
        'status' => DiningTableStatus::Payment,
    ]);
    $order = Order::factory()->for($this->outlet)->for($t1, 'diningTable')->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::Served,
        'payment_status' => PaymentStatus::Unpaid,
        'subtotal' => 60000,
        'total_amount' => 60000,
        'paid_amount' => 0,
    ]);
    $sr1 = ServiceRequest::query()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $t1->id,
        'order_id' => $order->id,
        'type' => ServiceRequestType::RequestBill,
        'status' => ServiceRequestStatus::Pending,
        'request_count' => 1,
    ]);
    $sr2 = ServiceRequest::query()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $t2->id,
        'order_id' => $order->id,
        'type' => ServiceRequestType::RequestBill,
        'status' => ServiceRequestStatus::Pending,
        'request_count' => 1,
    ]);

    $this->withToken($this->kasirToken)
        ->withHeader('Idempotency-Key', 'idem-group-settle')
        ->postJson('/api/orders/'.$order->id.'/payments/manual', [
            'amount' => 60000,
            'method' => 'cash',
        ])
        ->assertCreated();

    expect($t1->fresh()->status)->toBe(DiningTableStatus::Paid)
        ->and($t2->fresh()->status)->toBe(DiningTableStatus::Paid)
        ->and($sr1->fresh()->status)->toBe(ServiceRequestStatus::Completed)
        ->and($sr2->fresh()->status)->toBe(ServiceRequestStatus::Completed);
});

it('blocks close when an order is marked paid but still has remaining balance', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Paid,
    ]);
    Order::factory()->for($this->outlet)->for($table, 'diningTable')->create([
        'status' => OrderStatus::Served,
        'payment_status' => PaymentStatus::Paid,
        'subtotal' => 100000,
        'total_amount' => 100000,
        'paid_amount' => 50000,
    ]);

    $this->withToken($this->kasirToken)
        ->postJson('/api/tables/'.$table->id.'/close')
        ->assertStatus(409);

    $this->withToken($this->waiterToken)
        ->postJson('/api/tables/'.$table->id.'/close')
        ->assertStatus(409);
});

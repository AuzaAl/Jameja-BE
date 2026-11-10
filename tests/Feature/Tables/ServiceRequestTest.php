<?php

use App\Enums\Role as RoleEnum;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Events\ServiceRequested;
use App\Events\ServiceRequestUpdated;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\ServiceRequest;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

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

    $this->kitchen = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kitchen->assignRole(RoleEnum::Kitchen->value);
    $this->kitchenToken = outletTokenFor($this->kitchen, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create();
});

it('accepts a waiter call from the public QR without an active session ([11.15])', function () {
    Event::fake([ServiceRequested::class]);

    $this->postJson('/api/qr/'.$this->table->qr_token.'/call-waiter', [
        'notes' => 'Minta air putih',
    ])
        ->assertCreated()
        ->assertJsonPath('data.duplicate', false)
        ->assertJsonPath('data.request.type', ServiceRequestType::CallWaiter->value)
        ->assertJsonPath('data.request.status', ServiceRequestStatus::Pending->value)
        ->assertJsonPath('data.request.request_count', 1)
        ->assertJsonPath('data.request.notes', 'Minta air putih');

    $serviceRequest = ServiceRequest::query()->firstOrFail();

    expect($serviceRequest->outlet_id)->toBe($this->outlet->id)
        ->and($serviceRequest->dining_table_id)->toBe($this->table->id)
        ->and($serviceRequest->order_id)->toBeNull()
        ->and($serviceRequest->type)->toBe(ServiceRequestType::CallWaiter)
        ->and($serviceRequest->status)->toBe(ServiceRequestStatus::Pending);

    Event::assertDispatched(
        ServiceRequested::class,
        fn (ServiceRequested $event): bool => $event->serviceRequest->is($serviceRequest)
            && $event->broadcastAs() === 'service.requested'
            && $event->broadcastOn()[0]->name === 'private-outlet.'.$this->outlet->id.'.tables'
            && $event->broadcastOn()[1]->name === 'private-outlet.'.$this->outlet->id.'.waiter',
    );
});

it('deduplicates pending requests and increments the request count ([11.15], [11.16])', function () {
    Event::fake([ServiceRequested::class]);

    $first = $this->postJson('/api/qr/'.$this->table->qr_token.'/call-waiter')
        ->assertCreated();

    $second = $this->postJson('/api/qr/'.$this->table->qr_token.'/call-waiter')
        ->assertOk()
        ->assertJsonPath('data.duplicate', true)
        ->assertJsonPath('data.request.id', $first->json('data.request.id'))
        ->assertJsonPath('data.request.request_count', 2);

    expect(ServiceRequest::query()->count())->toBe(1)
        ->and(ServiceRequest::query()->firstOrFail()->request_count)->toBe(2);

    Event::assertDispatchedTimes(ServiceRequested::class, 1);
});

it('requires an active session for bill requests and links the session ([11.16])', function () {
    Event::fake([ServiceRequested::class]);

    $this->postJson('/api/qr/'.$this->table->qr_token.'/request-bill')
        ->assertStatus(409);

    $table = DiningTable::factory()->for($this->outlet)->create();
    $order = Order::factory()
        ->for($this->outlet)
        ->for($table, 'diningTable')
        ->newOrder()
        ->create();

    $this->postJson('/api/qr/'.$table->qr_token.'/request-bill')
        ->assertCreated()
        ->assertJsonPath('data.request.type', ServiceRequestType::RequestBill->value)
        ->assertJsonPath('data.request.session.id', $order->id);

    $serviceRequest = ServiceRequest::query()->firstOrFail();

    expect($serviceRequest->order_id)->toBe($order->id);

    Event::assertDispatched(
        ServiceRequested::class,
        fn (ServiceRequested $event): bool => $event->serviceRequest->is($serviceRequest)
            && $event->broadcastOn()[1]->name === 'private-outlet.'.$this->outlet->id.'.cashier',
    );
});

it('lists and updates service requests with outlet scoping and permissions ([11.15], [11.16])', function () {
    Event::fake([ServiceRequestUpdated::class]);

    $order = Order::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->newOrder()
        ->create();

    $serviceRequest = ServiceRequest::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->create([
            'order_id' => $order->id,
            'type' => ServiceRequestType::CallWaiter,
        ]);

    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create();
    ServiceRequest::factory()
        ->for($this->otherOutlet)
        ->for($otherTable, 'diningTable')
        ->create();

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/service-requests')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $serviceRequest->id);

    withBearerToken($this, $this->kitchenToken)
        ->getJson('/api/service-requests')
        ->assertForbidden();

    withBearerToken($this, $this->kasirToken)
        ->patchJson('/api/service-requests/'.$serviceRequest->id, [
            'status' => ServiceRequestStatus::Completed->value,
            'resolution_notes' => 'Pelanggan sudah dilayani',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', ServiceRequestStatus::Completed->value)
        ->assertJsonPath('data.handled_by.id', $this->kasir->id)
        ->assertJsonPath('data.resolution_notes', 'Pelanggan sudah dilayani');

    expect($serviceRequest->fresh()?->status)->toBe(ServiceRequestStatus::Completed)
        ->and($serviceRequest->fresh()?->handled_by)->toBe($this->kasir->id)
        ->and($serviceRequest->fresh()?->handled_at)->not->toBeNull();

    withBearerToken($this, $this->kasirToken)
        ->patchJson('/api/service-requests/'.$serviceRequest->id, [
            'status' => ServiceRequestStatus::Cancelled->value,
        ])
        ->assertStatus(409);

    Event::assertDispatched(
        ServiceRequestUpdated::class,
        fn (ServiceRequestUpdated $event): bool => $event->serviceRequest->is($serviceRequest)
            && $event->previousStatus === ServiceRequestStatus::Pending
            && $event->broadcastAs() === 'service.request.updated',
    );
});

it('shows only pending bill requests in the cashier inbox ([11.16])', function () {
    $order = Order::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->newOrder()
        ->create();

    $bill = ServiceRequest::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->create([
            'order_id' => $order->id,
            'type' => ServiceRequestType::RequestBill,
        ]);

    ServiceRequest::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->create(['type' => ServiceRequestType::CallWaiter]);

    ServiceRequest::factory()
        ->for($this->outlet)
        ->for($this->table, 'diningTable')
        ->completed()
        ->create(['type' => ServiceRequestType::RequestBill]);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/cashier/inbox')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $bill->id)
        ->assertJsonPath('data.0.type', ServiceRequestType::RequestBill->value);

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/cashier/inbox')
        ->assertForbidden();
});

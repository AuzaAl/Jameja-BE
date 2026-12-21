<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Events\OperationalAlertTriggered;
use App\Jobs\CheckOperationalAlertsJob;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\Alerts\OperationalAlertService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Cache::flush();

    $this->outlet = Outlet::factory()->create(['is_active' => true]);

    $this->admin = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    OperationalSetting::query()->create([
        'outlet_id' => $this->outlet->id,
        'notification_preferences' => [
            'paidUnclosedMinutes' => 5,
            'readyOverdueMinutes' => 3,
            'serviceRequestOverdueMinutes' => 2,
            'prepOverdueKitchenMinutes' => 15,
            'prepOverdueBarMinutes' => 8,
            'idleOccupiedMinutes' => 10,
            'paymentOverdueMinutes' => 15,
        ],
    ]);
});

it('keeps table status_changed_at unchanged when recording QR scans', function () {
    $originalTime = now()->subMinutes(12)->startOfSecond();
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Paid,
        'status_changed_at' => $originalTime,
    ]);

    $table->recordQrScan();
    $table->refresh();

    expect($table->status_changed_at?->toIso8601String())->toBe($originalTime->toIso8601String())
        ->and($table->qr_scans_today)->toBe(1);

    $table->update(['status' => DiningTableStatus::Available]);
    $table->refresh();

    expect($table->status_changed_at?->greaterThan($originalTime))->toBeTrue();
});

it('returns SLA operational alerts filtered by audience and clears once resolved', function () {
    $paidTable = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'T-04',
        'status' => DiningTableStatus::Paid,
        'status_changed_at' => now()->subMinutes(7),
    ]);
    Order::factory()->for($this->outlet)->for($paidTable, 'diningTable')->create([
        'status' => OrderStatus::Served,
        'payment_status' => PaymentStatus::Paid,
        'total_amount' => 50000,
        'paid_amount' => 50000,
        'status_changed_at' => now()->subMinutes(7),
    ]);

    $readyTable = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'T-05',
        'status' => DiningTableStatus::Ready,
        'status_changed_at' => now()->subMinutes(4),
    ]);
    $readyOrder = Order::factory()->for($this->outlet)->for($readyTable, 'diningTable')->create([
        'status' => OrderStatus::Ready,
        'payment_status' => PaymentStatus::Unpaid,
        'total_amount' => 75000,
        'paid_amount' => 0,
        'status_changed_at' => now()->subMinutes(4),
    ]);

    $callTable = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'T-06',
        'status' => DiningTableStatus::Occupied,
        'status_changed_at' => now()->subMinutes(12),
    ]);
    $sr = ServiceRequest::query()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $callTable->id,
        'type' => ServiceRequestType::CallWaiter,
        'status' => ServiceRequestStatus::Pending,
        'request_count' => 1,
    ]);
    $sr->forceFill([
        'created_at' => now()->subMinutes(3),
        'updated_at' => now()->subMinutes(3),
    ])->save();

    $cashierRes = $this->withToken($this->kasirToken)
        ->getJson('/api/operational-alerts?audience=cashier')
        ->assertOk();
    $cashierRules = collect($cashierRes->json('data'))->pluck('rule')->all();
    expect($cashierRules)->toContain('table.paid_overdue')
        ->not->toContain('order.ready_overdue')
        ->not->toContain('table.idle_no_order');

    $waiterRes = $this->withToken($this->waiterToken)
        ->getJson('/api/operational-alerts?audience=waiter')
        ->assertOk();
    $waiterRules = collect($waiterRes->json('data'))->pluck('rule')->all();
    expect($waiterRules)->toContain('table.paid_overdue')
        ->toContain('order.ready_overdue')
        ->toContain('service_request.overdue')
        ->toContain('table.idle_no_order');

    // Waiter can close a paid table to clear it, then alert disappears immediately.
    $this->withToken($this->waiterToken)
        ->postJson('/api/tables/'.$paidTable->id.'/close', ['reason' => 'Dibersihkan waiter'])
        ->assertOk();

    $readyOrder->update(['status' => OrderStatus::Served]);

    $after = $this->withToken($this->waiterToken)
        ->getJson('/api/operational-alerts?audience=waiter')
        ->assertOk();
    $afterRules = collect($after->json('data'))->pluck('rule')->all();
    expect($afterRules)->not->toContain('table.paid_overdue')
        ->not->toContain('order.ready_overdue');
});

it('forbids waiter from closing an unpaid occupied table', function () {
    $table = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
        'status_changed_at' => now()->subMinutes(15),
    ]);
    Order::factory()->for($this->outlet)->for($table, 'diningTable')->create([
        'status' => OrderStatus::Preparing,
        'payment_status' => PaymentStatus::Unpaid,
        'total_amount' => 45000,
        'paid_amount' => 0,
    ]);

    $this->withToken($this->waiterToken)
        ->postJson('/api/tables/'.$table->id.'/close')
        ->assertForbidden();
});

it('deduplicates CheckOperationalAlertsJob broadcasts per severity level', function () {
    Event::fake([OperationalAlertTriggered::class]);

    $table = DiningTable::factory()->for($this->outlet)->create([
        'code' => 'T-09',
        'status' => DiningTableStatus::Paid,
        'status_changed_at' => now()->subMinutes(6),
    ]);

    $job = new CheckOperationalAlertsJob;
    $service = app(OperationalAlertService::class);

    $job->handle($service);
    $job->handle($service);

    Event::assertDispatchedTimes(OperationalAlertTriggered::class, 1);

    // Escalation to critical (2x threshold = 10m) fires exactly once more.
    $table->update(['status_changed_at' => now()->subMinutes(11)]);
    $job->handle($service);
    $job->handle($service);

    Event::assertDispatchedTimes(OperationalAlertTriggered::class, 2);
});

it('persists new SLA thresholds and accepts in-app-email digestChannel', function () {
    $this->withToken($this->adminToken)
        ->putJson('/api/settings/operational', [
            'notification_preferences' => [
                'paidUnclosedMinutes' => 7,
                'readyOverdueMinutes' => 4,
                'digestChannel' => 'in-app-email',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.notification_preferences.paidUnclosedMinutes', 7)
        ->assertJsonPath('data.notification_preferences.readyOverdueMinutes', 4)
        ->assertJsonPath('data.notification_preferences.serviceRequestOverdueMinutes', 2)
        ->assertJsonPath('data.notification_preferences.digestChannel', 'email');
});

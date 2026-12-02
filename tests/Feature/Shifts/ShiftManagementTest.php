<?php

use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\ShiftStatus;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['auth.session_lock_minutes' => 240]);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->otherKasir = User::factory()->create(['outlet_id' => $this->otherOutlet->id]);
    $this->otherKasir->assignRole(RoleEnum::Kasir->value);
    $this->otherKasirToken = outletTokenFor($this->otherKasir, $this->otherOutlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    $this->kitchen = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kitchen->assignRole(RoleEnum::Kitchen->value);
    $this->kitchenToken = outletTokenFor($this->kitchen, $this->outlet);

    $this->travelTo('2026-11-09 08:00:00');
});

afterEach(function () {
    $this->travelBack();
});

it('opens one shift per outlet and keeps the active shift available ([11.12])', function () {
    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/open', [
            'opening_cash' => 500_000,
            'opening_notes' => 'Modal awal kasir pagi',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', ShiftStatus::Open->value)
        ->assertJsonPath('data.opening_cash', 500_000)
        ->assertJsonPath('data.opened_by.id', $this->kasir->id)
        ->assertJsonPath('data.outlet_id', $this->outlet->id)
        ->assertJsonPath('data.expected_cash', null)
        ->assertJsonPath('data.counted_cash', null);

    $shiftId = (int) $response->json('data.id');

    expect(Shift::query()->find($shiftId)?->opened_by)->toBe($this->kasir->id);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 100_000])
        ->assertStatus(409);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts/active')
        ->assertOk()
        ->assertJsonPath('data.id', $shiftId)
        ->assertJsonPath('data.status', ShiftStatus::Open->value);

    withBearerToken($this, $this->otherKasirToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 250_000])
        ->assertCreated()
        ->assertJsonPath('data.outlet_id', $this->otherOutlet->id);
});

it('closes a shift, reconciles physical cash, and reports the shift summary ([11.12], [11.13])', function () {
    shiftTestPayment(
        shiftTestOrder($this->outlet, $this->kasir),
        50_000,
        'cash',
        Carbon::parse('2026-11-09 07:30:00'),
    );

    $openResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 500_000]);

    $openResponse->assertCreated();

    $shiftId = (int) $openResponse->json('data.id');

    $this->travelTo('2026-11-09 08:15:00');

    shiftTestPayment(
        shiftTestOrder($this->outlet, $this->kasir),
        100_000,
        'cash',
    );
    shiftTestPayment(
        shiftTestOrder($this->outlet, $this->kasir),
        75_000,
        'qris',
    );
    shiftTestPayment(
        shiftTestOrder($this->outlet, $this->kasir),
        30_000,
        'qris',
        Carbon::parse('2026-11-09 08:15:00'),
        Carbon::parse('2026-11-09 08:45:00'),
        PaymentStatus::Refunded,
    );
    Payment::factory()
        ->for(shiftTestOrder($this->outlet, $this->kasir))
        ->create([
            'method' => 'qris',
            'status' => PaymentStatus::Pending,
            'amount' => 20_000,
            'paid_at' => null,
        ]);

    $this->travelTo('2026-11-09 09:00:00');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', [
            'counted_cash' => 595_000,
            'closing_notes' => 'Tanpa supervisor PIN',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'supervisor_pin_required');

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'payments.process');

    $closeResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', [
            'counted_cash' => 595_000,
            'cash_breakdown' => [
                100_000 => 5,
                50_000 => 1,
                20_000 => 2,
                5_000 => 1,
            ],
            'closing_notes' => 'Kurang Rp5.000 saat hitung fisik',
            'step_up_token' => $stepUpToken,
        ]);

    $closeResponse->assertOk()
        ->assertJsonPath('data.status', ShiftStatus::Closed->value)
        ->assertJsonPath('data.opening_cash', 500_000)
        ->assertJsonPath('data.expected_cash', 600_000)
        ->assertJsonPath('data.counted_cash', 595_000)
        ->assertJsonPath('data.cash_difference', -5_000)
        ->assertJsonPath('data.difference_status', 'short')
        ->assertJsonPath('data.difference_status_label', 'Kurang')
        ->assertJsonPath('data.total_sales', 205_000)
        ->assertJsonPath('data.cash_sales', 100_000)
        ->assertJsonPath('data.non_cash_sales', 105_000)
        ->assertJsonPath('data.total_refunds', 30_000)
        ->assertJsonPath('data.cash_refunds', 0)
        ->assertJsonPath('data.net_sales', 175_000)
        ->assertJsonPath('data.total_orders', 3)
        ->assertJsonPath('data.closed_by.id', $this->kasir->id)
        ->assertJsonPath('data.closing_notes', 'Kurang Rp5.000 saat hitung fisik');

    expect($closeResponse->json('data.cash_breakdown'))->toBe([
        100_000 => 5,
        50_000 => 1,
        20_000 => 2,
        5_000 => 1,
    ]);

    $report = withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts/'.$shiftId.'/report');

    $report->assertOk()
        ->assertJsonPath('data.shift.id', $shiftId)
        ->assertJsonPath('data.summary.total_sales', 205_000)
        ->assertJsonPath('data.summary.cash_sales', 100_000)
        ->assertJsonPath('data.summary.non_cash_sales', 105_000)
        ->assertJsonPath('data.summary.total_refunds', 30_000)
        ->assertJsonPath('data.summary.net_sales', 175_000)
        ->assertJsonPath('data.summary.total_orders', 3)
        ->assertJsonPath('data.summary.expected_cash', 600_000)
        ->assertJsonPath('data.summary.counted_cash', 595_000)
        ->assertJsonPath('data.summary.cash_difference', -5_000)
        ->assertJsonPath('data.summary.payment_methods.0.method', 'cash')
        ->assertJsonPath('data.summary.payment_methods.0.total', 100_000)
        ->assertJsonPath('data.summary.payment_methods.1.method', 'qris')
        ->assertJsonPath('data.summary.payment_methods.1.total', 105_000);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/reports/shifts/'.$shiftId)
        ->assertOk()
        ->assertJsonPath('data.summary.total_orders', 3);

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', ['counted_cash' => 595_000])
        ->assertStatus(409);

    $shift = Shift::query()->findOrFail($shiftId);

    expect($shift->status)->toBe(ShiftStatus::Closed)
        ->and($shift->closed_by)->toBe($this->kasir->id)
        ->and($shift->closed_at)->not->toBeNull();
});

it('subtracts cash refunds from the expected cash drawer ([11.12])', function () {
    $openResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 300_000]);

    $shiftId = (int) $openResponse->json('data.id');

    $this->travelTo('2026-11-09 08:30:00');

    shiftTestPayment(
        shiftTestOrder($this->outlet, $this->kasir),
        100_000,
        'cash',
        Carbon::parse('2026-11-09 08:20:00'),
        Carbon::parse('2026-11-09 08:40:00'),
        PaymentStatus::Refunded,
    );

    $this->travelTo('2026-11-09 09:00:00');

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'payments.process');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', [
            'counted_cash' => 300_000,
            'step_up_token' => $stepUpToken,
        ])
        ->assertOk()
        ->assertJsonPath('data.total_sales', 100_000)
        ->assertJsonPath('data.cash_sales', 100_000)
        ->assertJsonPath('data.cash_refunds', 100_000)
        ->assertJsonPath('data.total_refunds', 100_000)
        ->assertJsonPath('data.net_sales', 0)
        ->assertJsonPath('data.expected_cash', 300_000)
        ->assertJsonPath('data.cash_difference', 0)
        ->assertJsonPath('data.difference_status', 'balanced');
});

it('rejects a cash breakdown that does not match the counted cash ([11.12])', function () {
    $openResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 100_000]);

    $shiftId = (int) $openResponse->json('data.id');

    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', [
            'counted_cash' => 100_000,
            'cash_breakdown' => [100_000 => 2],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('counted_cash');

    expect(Shift::query()->findOrFail($shiftId)->status)->toBe(ShiftStatus::Open);
});

it('scopes shift reports to the selected outlet and enforces permissions ([11.12], [11.13])', function () {
    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 100_000])
        ->assertForbidden();

    $openResponse = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/shifts/open', ['opening_cash' => 100_000]);

    $shiftId = (int) $openResponse->json('data.id');

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/shifts/active')
        ->assertForbidden();
    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/shifts/'.$shiftId.'/report')
        ->assertForbidden();
    withBearerToken($this, $this->kitchenToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', ['counted_cash' => 100_000])
        ->assertForbidden();

    withBearerToken($this, $this->otherKasirToken)
        ->getJson('/api/shifts/'.$shiftId.'/report')
        ->assertNotFound();
    withBearerToken($this, $this->otherKasirToken)
        ->postJson('/api/shifts/'.$shiftId.'/close', ['counted_cash' => 100_000])
        ->assertNotFound();

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts/'.$shiftId)
        ->assertOk()
        ->assertJsonPath('data.id', $shiftId);
});

it('lists shifts for the selected outlet with status and date filters ([11.13])', function () {
    Shift::factory()
        ->for($this->outlet)
        ->for($this->kasir, 'openedBy')
        ->closed()
        ->create(['opened_at' => Carbon::parse('2026-11-08 08:00:00')]);

    Shift::factory()
        ->for($this->outlet)
        ->for($this->kasir, 'openedBy')
        ->create(['opened_at' => Carbon::parse('2026-11-09 08:00:00')]);

    Shift::factory()
        ->for($this->otherOutlet)
        ->for($this->otherKasir, 'openedBy')
        ->closed()
        ->create(['opened_at' => Carbon::parse('2026-11-08 09:00:00')]);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts?status=closed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', ShiftStatus::Closed->value);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts?from=2026-11-09&to=2026-11-09')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', ShiftStatus::Open->value);

    withBearerToken($this, $this->kasirToken)
        ->getJson('/api/shifts/active')
        ->assertOk()
        ->assertJsonPath('data.status', ShiftStatus::Open->value);

    withBearerToken($this, $this->otherKasirToken)
        ->getJson('/api/shifts')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.outlet_id', $this->otherOutlet->id);
});

function shiftTestOrder(Outlet $outlet, User $openedBy): Order
{
    $table = DiningTable::factory()->for($outlet)->create();

    return Order::factory()
        ->for($outlet)
        ->for($table, 'diningTable')
        ->for($openedBy, 'openedBy')
        ->paid()
        ->create();
}

function shiftTestPayment(
    Order $order,
    int $amount,
    string $method,
    ?Carbon $paidAt = null,
    ?Carbon $refundedAt = null,
    PaymentStatus $status = PaymentStatus::Paid,
): Payment {
    return Payment::factory()
        ->for($order)
        ->create([
            'provider' => $method === 'cash' ? 'manual' : 'midtrans',
            'method' => $method,
            'status' => $status,
            'amount' => $amount,
            'paid_at' => $paidAt ?? now(),
            'refunded_at' => $refundedAt,
        ]);
}

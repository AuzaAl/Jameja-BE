<?php

use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();

    $this->admin = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->table = DiningTable::factory()->for($this->outlet)->create();

    $this->order = Order::factory()->newOrder()->create([
        'outlet_id' => $this->outlet->id,
        'dining_table_id' => $this->table->id,
        'opened_by' => $this->kasir->id,
        'subtotal' => 60_000,
        'total_amount' => 60_000,
    ]);

    $this->item1 = OrderItem::factory()->create([
        'order_id' => $this->order->id,
        'menu_name' => 'Nasi Goreng',
        'unit_price' => 30_000,
        'quantity' => 1,
        'line_total' => 30_000,
        'station' => Station::Kitchen,
    ]);

    $this->item2 = OrderItem::factory()->create([
        'order_id' => $this->order->id,
        'menu_name' => 'Es Teh',
        'unit_price' => 30_000,
        'quantity' => 1,
        'line_total' => 30_000,
        'station' => Station::Bar,
    ]);
});

it('allows admin to void an order item with audit logging and recalculation ([05.17])', function () {
    $response = withBearerToken($this, $this->adminToken)
        ->postJson('/api/actions/void', [
            'order_id' => $this->order->id,
            'item_id' => $this->item1->id,
            'reason' => 'Pelanggan salah pesan item ini',
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.voided', true)
        ->assertJsonPath('data.order.subtotal', 30_000)
        ->assertJsonPath('data.voided_item.id', $this->item1->id)
        ->assertJsonPath('data.audit_log_id', fn ($id) => is_int($id));

    expect($this->item1->fresh()->voided_at)->not->toBeNull()
        ->and($this->item1->fresh()->voided_by)->toBe($this->admin->id)
        ->and($this->order->fresh()->subtotal)->toBe(30_000);

    $activity = Activity::query()->where('log_name', 'sensitive_action')->latest('id')->first();
    expect($activity)->not->toBeNull()
        ->and($response->json('data.audit_log_id'))->toBe($activity->id)
        ->and($activity->description)->toContain('void item')
        ->and($activity->causer_id)->toBe($this->admin->id);
});

it('rejects voiding the last remaining active item on an order ([05.17])', function () {
    // Void item 1 first
    withBearerToken($this, $this->adminToken)
        ->postJson('/api/actions/void', [
            'order_id' => $this->order->id,
            'item_id' => $this->item1->id,
            'reason' => 'Salah pesan',
        ])
        ->assertOk();

    // Try to void item 2 (last remaining)
    withBearerToken($this, $this->adminToken)
        ->postJson('/api/actions/void', [
            'order_id' => $this->order->id,
            'item_id' => $this->item2->id,
            'reason' => 'Salah pesan lagi',
        ])
        ->assertStatus(409);
});

it('allows kasir to apply <=15% discount directly and requires supervisor step-up above 15% ([05.17])', function () {
    // 15% discount (9_000 / 60_000) succeeds without supervisor PIN
    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $this->order->id,
            'discount_amount' => 9_000,
            'reason' => 'Promo standar 15%',
        ])
        ->assertOk()
        ->assertJsonPath('data.order.discount_amount', 9_000);

    // >15% discount (10_000 / 60_000) requires supervisor step-up
    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $this->order->id,
            'discount_amount' => 10_000,
            'reason' => 'Diskon member VIP',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'supervisor_pin_required');

    // Wrong-permission step-up token is rejected
    $wrongPermToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'orders.cancel');
    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $this->order->id,
            'discount_amount' => 10_000,
            'reason' => 'Diskon member VIP',
            'step_up_token' => $wrongPermToken,
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'invalid_step_up_token');

    $stepUpToken = supervisorStepUpTokenFor($this, $this->kasirToken, $this->outlet, 'orders.discount');

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $this->order->id,
            'discount_amount' => 10_000,
            'reason' => 'Diskon member VIP',
            'step_up_token' => $stepUpToken,
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.discount_applied', true)
        ->assertJsonPath('data.order.discount_amount', 10_000)
        ->assertJsonPath('data.order.total_amount', 50_000)
        ->assertJsonPath('data.audit_log_id', fn ($id) => is_int($id));

    expect($this->order->fresh()->discount_amount)->toBe(10_000)
        ->and($this->order->fresh()->total_amount)->toBe(50_000);

    // Replaying single-use step-up token is rejected
    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $this->order->id,
            'discount_amount' => 12_000,
            'reason' => 'Diskon ulang',
            'step_up_token' => $stepUpToken,
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'invalid_step_up_token');

    $activity = Activity::query()->where('log_name', 'sensitive_action')->latest('id')->first();
    expect($activity)->not->toBeNull()
        ->and($response->json('data.audit_log_id'))->toBe($activity->id)
        ->and($activity->properties['authorized_by_name'] ?? null)->not->toBeEmpty()
        ->and($activity->description)->toContain('diskon');
});

it('rejects void by item_name when more than one active item matches ([05.17])', function () {
    $duplicate = OrderItem::factory()->create([
        'order_id' => $this->order->id,
        'menu_name' => 'Nasi Goreng',
        'unit_price' => 30_000,
        'quantity' => 1,
        'line_total' => 30_000,
        'station' => Station::Kitchen,
    ]);

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/actions/void', [
            'order_id' => $this->order->id,
            'item_name' => 'Nasi Goreng',
            'reason' => 'Salah input',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('item_id');

    expect($this->item1->fresh()->voided_at)->toBeNull()
        ->and($duplicate->fresh()->voided_at)->toBeNull();
});

it('rejects discount exceeding order subtotal ([05.17])', function () {
    withBearerToken($this, $this->kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $this->order->id,
            'discount_amount' => 100_000,
            'reason' => 'Diskon berlebihan',
        ])
        ->assertStatus(422)
        ->assertJsonPath('success', false);
});

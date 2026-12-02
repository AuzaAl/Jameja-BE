<?php

use App\Enums\DiningTableStatus;
use App\Enums\Permission as PermissionEnum;
use App\Enums\Role as RoleEnum;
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
});

function withStaffToken(mixed $test, string $token): mixed
{
    app('auth')->forgetGuards();

    return $test->withHeader('Authorization', 'Bearer '.$token);
}

it('seeds all 6 roles and granular permissions ([05.15], [05.16])', function () {
    $adminUser = User::factory()->create();
    $adminUser->assignRole(RoleEnum::Admin->value);

    $supervisorUser = User::factory()->create();
    $supervisorUser->assignRole(RoleEnum::Supervisor->value);

    $kasirUser = User::factory()->create();
    $kasirUser->assignRole(RoleEnum::Kasir->value);

    $waiterUser = User::factory()->create();
    $waiterUser->assignRole(RoleEnum::Waiter->value);

    $kitchenUser = User::factory()->create();
    $kitchenUser->assignRole(RoleEnum::Kitchen->value);

    $barUser = User::factory()->create();
    $barUser->assignRole(RoleEnum::Bar->value);

    // Admin has all permissions via Gate or role
    expect($adminUser->can(PermissionEnum::OrdersVoid->value))->toBeTrue()
        ->and($adminUser->can(PermissionEnum::OrdersDiscount->value))->toBeTrue()
        ->and($adminUser->can(PermissionEnum::TablesClose->value))->toBeTrue()
        ->and($adminUser->can(PermissionEnum::AuditView->value))->toBeTrue();

    // Supervisor has operational + staff/table manage permissions, stock toggle, but NOT menu catalog or outlets.manage
    expect($supervisorUser->can(PermissionEnum::OrdersVoid->value))->toBeTrue()
        ->and($supervisorUser->can(PermissionEnum::MenuToggleAvailability->value))->toBeTrue()
        ->and($supervisorUser->can(PermissionEnum::MenuManage->value))->toBeFalse()
        ->and($supervisorUser->can(PermissionEnum::TablesManage->value))->toBeTrue()
        ->and($supervisorUser->can(PermissionEnum::UsersManage->value))->toBeTrue()
        ->and($supervisorUser->can(PermissionEnum::OutletsManage->value))->toBeFalse();

    // Kasir has discount, table close, and menu availability toggle, but NOT void, audit, or menu catalog manage
    expect($kasirUser->can(PermissionEnum::OrdersDiscount->value))->toBeTrue()
        ->and($kasirUser->can(PermissionEnum::TablesClose->value))->toBeTrue()
        ->and($kasirUser->can(PermissionEnum::MenuToggleAvailability->value))->toBeTrue()
        ->and($kasirUser->can(PermissionEnum::MenuManage->value))->toBeFalse()
        ->and($kasirUser->can(PermissionEnum::OrdersVoid->value))->toBeFalse()
        ->and($kasirUser->can(PermissionEnum::AuditView->value))->toBeFalse();

    // Waiter has ordering view/create, but NO sensitive actions or menu availability toggle
    expect($waiterUser->can(PermissionEnum::OrdersCreate->value))->toBeTrue()
        ->and($waiterUser->can(PermissionEnum::OrdersDiscount->value))->toBeFalse()
        ->and($waiterUser->can(PermissionEnum::TablesClose->value))->toBeFalse()
        ->and($waiterUser->can(PermissionEnum::OrdersVoid->value))->toBeFalse()
        ->and($waiterUser->can(PermissionEnum::MenuToggleAvailability->value))->toBeFalse();

    // Kitchen & Bar can toggle stock availability, not global catalog management
    expect($kitchenUser->can(PermissionEnum::KdsKitchenView->value))->toBeTrue()
        ->and($kitchenUser->can(PermissionEnum::MenuToggleAvailability->value))->toBeTrue()
        ->and($kitchenUser->can(PermissionEnum::OrdersCreate->value))->toBeFalse()
        ->and($barUser->can(PermissionEnum::KdsBarView->value))->toBeTrue()
        ->and($barUser->can(PermissionEnum::MenuToggleAvailability->value))->toBeTrue()
        ->and($barUser->can(PermissionEnum::KdsKitchenView->value))->toBeFalse();
});

it('restricts void to admin only and logs to activitylog ([05.16], [05.17])', function () {
    $outlet = Outlet::factory()->create();
    $table = DiningTable::factory()->for($outlet)->create();
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $outlet->id,
        'dining_table_id' => $table->id,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_name' => 'Nasi Goreng',
        'line_total' => 30000,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_name' => 'Es Teh',
        'line_total' => 10000,
    ]);

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);

    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(RoleEnum::Kasir->value);

    $waiter = User::factory()->create(['outlet_id' => $outlet->id]);
    $waiter->assignRole(RoleEnum::Waiter->value);

    $adminToken = $admin->createToken('test', ['*'])->plainTextToken;
    $kasirToken = $kasir->createToken('test', ['*'])->plainTextToken;
    $waiterToken = $waiter->createToken('test', ['*'])->plainTextToken;

    // Admin selects outlet first
    withStaffToken($this, $adminToken)
        ->putJson('/api/auth/outlet', ['outlet_id' => $outlet->id]);

    // Kasir is blocked from void
    withStaffToken($this, $kasirToken)
        ->postJson('/api/actions/void', [
            'order_id' => $order->id,
            'item_name' => 'Nasi Goreng',
            'reason' => 'Salah input',
        ])
        ->assertForbidden();

    // Waiter is blocked from void
    withStaffToken($this, $waiterToken)
        ->postJson('/api/actions/void', [
            'order_id' => $order->id,
            'item_name' => 'Nasi Goreng',
            'reason' => 'Salah input',
        ])
        ->assertForbidden();

    // Admin is allowed and action is logged
    $response = withStaffToken($this, $adminToken)
        ->postJson('/api/actions/void', [
            'order_id' => $order->id,
            'item_name' => 'Nasi Goreng',
            'reason' => 'Pelanggan membatalkan sebelum dimasak',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.voided', true);

    // Verify Activitylog record exists
    $activity = Activity::where('log_name', 'sensitive_action')
        ->where('properties->action_type', 'void')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($admin->id)
        ->and($activity->properties['order_id'])->toBe($order->id)
        ->and($activity->properties['reason'])->toBe('Pelanggan membatalkan sebelum dimasak');
});

it('allows admin and kasir to apply discounts and blocks waiter ([05.17])', function () {
    $outlet = Outlet::factory()->create();
    $table = DiningTable::factory()->for($outlet)->create();
    $order = Order::factory()->newOrder()->create([
        'outlet_id' => $outlet->id,
        'dining_table_id' => $table->id,
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'menu_name' => 'Nasi Goreng',
        'line_total' => 50000,
    ]);

    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(RoleEnum::Kasir->value);

    $waiter = User::factory()->create(['outlet_id' => $outlet->id]);
    $waiter->assignRole(RoleEnum::Waiter->value);

    $kasirToken = $kasir->createToken('test')->plainTextToken;
    $waiterToken = $waiter->createToken('test')->plainTextToken;

    // Waiter is blocked from discount
    withStaffToken($this, $waiterToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $order->id,
            'discount_amount' => 10000,
            'reason' => 'Promo member',
        ])
        ->assertForbidden();

    // Kasir without supervisor step-up is blocked from discounts exceeding 15%
    withStaffToken($this, $kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $order->id,
            'discount_amount' => 10000,
            'reason' => 'Promo member VIP',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'supervisor_pin_required');

    // Kasir with verified supervisor step-up token can apply >15% discount
    $stepUpToken = supervisorStepUpTokenFor($this, $kasirToken, $outlet, PermissionEnum::OrdersDiscount->value);

    $response = withStaffToken($this, $kasirToken)
        ->postJson('/api/actions/discount', [
            'order_id' => $order->id,
            'discount_amount' => 10000,
            'reason' => 'Promo member VIP',
            'step_up_token' => $stepUpToken,
        ]);

    $response->assertOk()
        ->assertJsonPath('data.discount_applied', true);

    $activity = Activity::where('log_name', 'sensitive_action')
        ->where('properties->action_type', 'discount')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($kasir->id)
        ->and((int) $activity->properties['discount_amount'])->toBe(10000);
});

it('allows kasir to close table and logs to activitylog ([05.17])', function () {
    $outlet = Outlet::factory()->create();
    $table = DiningTable::factory()->create([
        'outlet_id' => $outlet->id,
        'status' => DiningTableStatus::Occupied,
    ]);

    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(RoleEnum::Kasir->value);

    $waiter = User::factory()->create(['outlet_id' => $outlet->id]);
    $waiter->assignRole(RoleEnum::Waiter->value);

    $kasirToken = $kasir->createToken('test')->plainTextToken;
    $waiterToken = $waiter->createToken('test')->plainTextToken;

    // Waiter cannot close table
    withStaffToken($this, $waiterToken)
        ->postJson("/api/tables/{$table->id}/close")
        ->assertForbidden();

    // Kasir can close table
    $response = withStaffToken($this, $kasirToken)
        ->postJson("/api/tables/{$table->id}/close", ['reason' => 'Pelanggan sudah bayar lunas']);

    $response->assertOk()
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value);

    expect($table->fresh()->status)->toBe(DiningTableStatus::Available);

    $activity = Activity::where('log_name', 'sensitive_action')
        ->where('properties->action_type', 'close_table')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($kasir->id)
        ->and($activity->subject_id)->toBe($table->id);
});

it('allows only admin to access audit log endpoint ([05.17])', function () {
    $outlet = Outlet::factory()->create();

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);

    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(RoleEnum::Kasir->value);

    $adminToken = $admin->createToken('test')->plainTextToken;
    $kasirToken = $kasir->createToken('test')->plainTextToken;

    withStaffToken($this, $adminToken)
        ->putJson('/api/auth/outlet', ['outlet_id' => $outlet->id]);

    // Kasir cannot view audit logs
    withStaffToken($this, $kasirToken)
        ->getJson('/api/audit/sensitive-actions')
        ->assertForbidden();

    // Admin can view audit logs
    withStaffToken($this, $adminToken)
        ->getJson('/api/audit/sensitive-actions')
        ->assertOk()
        ->assertJsonStructure(['data']);
});

it('scopes sensitive audit logs to the active outlet and supports action_type filter', function () {
    $outlet = Outlet::factory()->create();
    $otherOutlet = Outlet::factory()->create();

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);
    $adminToken = $admin->createToken('test')->plainTextToken;

    activity('sensitive_action')
        ->causedBy($admin)
        ->withProperties(['outlet_id' => $outlet->id, 'action_type' => 'void'])
        ->log('Void di outlet aktif');

    activity('sensitive_action')
        ->causedBy($admin)
        ->withProperties(['outlet_id' => $otherOutlet->id, 'action_type' => 'discount'])
        ->log('Diskon di outlet lain');

    withStaffToken($this, $adminToken)
        ->putJson('/api/auth/outlet', ['outlet_id' => $outlet->id]);

    $response = withStaffToken($this, $adminToken)
        ->getJson('/api/audit/sensitive-actions?per_page=10');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.action_type', 'void')
        ->assertJsonPath('data.0.properties.outlet_id', $outlet->id)
        ->assertJsonPath('meta.per_page', 10)
        ->assertJsonPath('meta.total', 1);

    withStaffToken($this, $adminToken)
        ->getJson('/api/audit/sensitive-actions?action_type=discount')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

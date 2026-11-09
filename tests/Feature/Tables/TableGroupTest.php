<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\TableGroupStatus;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\TableGroup;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);
});

it('groups multiple available tables without active session', function () {
    $table1 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T1', 'capacity' => 2]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T2', 'capacity' => 4]);

    $response = withBearerToken($this, $this->waiterToken)
        ->postJson('/api/table-groups', [
            'table_ids' => [$table1->id, $table2->id],
            'name' => 'VIP Group',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'VIP Group')
        ->assertJsonPath('data.status', TableGroupStatus::Active->value)
        ->assertJsonPath('data.total_capacity', 6)
        ->assertJsonPath('data.tables_count', 2);

    expect($table1->fresh()->table_group_id)->not->toBeNull()
        ->and($table2->fresh()->table_group_id)->not->toBeNull()
        ->and($table1->fresh()->table_group_id)->toBe($table2->fresh()->table_group_id);
});

it('groups tables where one table already has an active session and occupies the other table', function () {
    Event::fake([TableStatusChanged::class]);

    $table1 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T1', 'status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T2', 'status' => DiningTableStatus::Available]);

    $order = Order::factory()->for($this->outlet)->for($table1)->create([
        'status' => OrderStatus::New,
        'payment_status' => PaymentStatus::Unpaid,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/table-groups', [
            'table_ids' => [$table1->id, $table2->id],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.display_name', 'Meja T1 + T2')
        ->assertJsonPath('data.status', TableGroupStatus::Active->value)
        ->assertJsonPath('data.active_order.id', $order->id);

    $groupId = $response->json('data.id');

    expect($order->fresh()->table_group_id)->toBe($groupId)
        ->and($table2->fresh()->status)->toBe(DiningTableStatus::Occupied)
        ->and($table2->fresh()->table_group_id)->toBe($groupId);

    Event::assertDispatched(TableStatusChanged::class, function ($event) use ($table2) {
        return $event->table->id === $table2->id
            && $event->previousStatus === DiningTableStatus::Available;
    });
});

it('rejects grouping when multiple tables already have active sessions', function () {
    $table1 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);

    Order::factory()->for($this->outlet)->for($table1)->create(['status' => OrderStatus::New]);
    Order::factory()->for($this->outlet)->for($table2)->create(['status' => OrderStatus::New]);

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/table-groups', [
            'table_ids' => [$table1->id, $table2->id],
        ]);

    $response->assertStatus(409)
        ->assertJsonPath('message', 'Hanya boleh ada satu meja dengan sesi aktif saat penggabungan meja.');
});

it('rejects grouping if a table already belongs to another group', function () {
    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1 = DiningTable::factory()->for($this->outlet)->create(['table_group_id' => $group->id]);
    $table2 = DiningTable::factory()->for($this->outlet)->create();

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/table-groups', [
            'table_ids' => [$table1->id, $table2->id],
        ]);

    $response->assertStatus(409);
});

it('rejects grouping with less than 2 tables', function () {
    $table1 = DiningTable::factory()->for($this->outlet)->create();

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/table-groups', [
            'table_ids' => [$table1->id],
        ]);

    $response->assertStatus(422);
});

it('adds an available table to an active group', function () {
    Event::fake([TableStatusChanged::class]);

    $table1 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table3 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Available]);

    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1->update(['table_group_id' => $group->id]);
    $table2->update(['table_group_id' => $group->id]);

    $order = Order::factory()->for($this->outlet)->for($table1)->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::New,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/table-groups/'.$group->id.'/tables', [
            'table_id' => $table3->id,
        ]);

    $response->assertOk()
        ->assertJsonPath('data.tables_count', 3);

    expect($table3->fresh()->table_group_id)->toBe($group->id)
        ->and($table3->fresh()->status)->toBe(DiningTableStatus::Occupied);

    Event::assertDispatched(TableStatusChanged::class, function ($event) use ($table3) {
        return $event->table->id === $table3->id;
    });
});

it('removes a table from a group of 3 and returns it to available', function () {
    Event::fake([TableStatusChanged::class]);

    $table1 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table3 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);

    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1->update(['table_group_id' => $group->id]);
    $table2->update(['table_group_id' => $group->id]);
    $table3->update(['table_group_id' => $group->id]);

    Order::factory()->for($this->outlet)->for($table1)->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::New,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->deleteJson('/api/table-groups/'.$group->id.'/tables/'.$table3->id);

    $response->assertOk()
        ->assertJsonPath('data.tables_count', 2);

    expect($table3->fresh()->table_group_id)->toBeNull()
        ->and($table3->fresh()->status)->toBe(DiningTableStatus::Available)
        ->and($group->fresh()->status)->toBe(TableGroupStatus::Active);

    Event::assertDispatched(TableStatusChanged::class, function ($event) use ($table3) {
        return $event->table->id === $table3->id
            && $event->table->status === DiningTableStatus::Available;
    });
});

it('dissolves the group when table count drops below 2 after removing a table', function () {
    $table1 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);

    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1->update(['table_group_id' => $group->id]);
    $table2->update(['table_group_id' => $group->id]);

    $order = Order::factory()->for($this->outlet)->for($table1)->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::New,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->deleteJson('/api/table-groups/'.$group->id.'/tables/'.$table2->id);

    $response->assertOk()
        ->assertJsonPath('data.status', TableGroupStatus::Closed->value);

    expect($table2->fresh()->table_group_id)->toBeNull()
        ->and($table2->fresh()->status)->toBe(DiningTableStatus::Available)
        ->and($table1->fresh()->table_group_id)->toBeNull()
        ->and($table1->fresh()->status)->toBe(DiningTableStatus::Occupied)
        ->and($order->fresh()->table_group_id)->toBeNull();
});

it('dissolves the entire table group manually', function () {
    Event::fake([TableStatusChanged::class]);

    $table1 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['status' => DiningTableStatus::Occupied]);

    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1->update(['table_group_id' => $group->id]);
    $table2->update(['table_group_id' => $group->id]);

    $order = Order::factory()->for($this->outlet)->for($table1)->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::New,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/table-groups/'.$group->id.'/dissolve');

    $response->assertOk()
        ->assertJsonPath('data.status', TableGroupStatus::Closed->value);

    expect($table2->fresh()->table_group_id)->toBeNull()
        ->and($table2->fresh()->status)->toBe(DiningTableStatus::Available)
        ->and($table1->fresh()->table_group_id)->toBeNull()
        ->and($order->fresh()->table_group_id)->toBeNull();
});

it('releases all grouped tables and closes the group when table session is closed', function () {
    Event::fake([TableStatusChanged::class]);

    $table1 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T1', 'status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T2', 'status' => DiningTableStatus::Occupied]);

    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1->update(['table_group_id' => $group->id]);
    $table2->update(['table_group_id' => $group->id]);

    Order::factory()->for($this->outlet)->for($table1)->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::Served,
        'payment_status' => PaymentStatus::Paid,
        'total_amount' => 100000,
        'paid_amount' => 100000,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->postJson('/api/tables/'.$table1->id.'/close', [
            'reason' => 'Tamu selesai makan dan lunas',
        ]);

    $response->assertOk();

    expect($table1->fresh()->status)->toBe(DiningTableStatus::Available)
        ->and($table1->fresh()->table_group_id)->toBeNull()
        ->and($table2->fresh()->status)->toBe(DiningTableStatus::Available)
        ->and($table2->fresh()->table_group_id)->toBeNull()
        ->and($group->fresh()->status)->toBe(TableGroupStatus::Closed);
});

it('returns grouped active session when querying summary of an affiliated table', function () {
    $table1 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T1', 'status' => DiningTableStatus::Occupied]);
    $table2 = DiningTable::factory()->for($this->outlet)->create(['code' => 'T2', 'status' => DiningTableStatus::Occupied]);

    $group = TableGroup::factory()->for($this->outlet)->create();
    $table1->update(['table_group_id' => $group->id]);
    $table2->update(['table_group_id' => $group->id]);

    $order = Order::factory()->for($this->outlet)->for($table1)->create([
        'table_group_id' => $group->id,
        'status' => OrderStatus::New,
        'payment_status' => PaymentStatus::Unpaid,
        'total_amount' => 150000,
    ]);

    $response = withBearerToken($this, $this->kasirToken)
        ->getJson('/api/tables/'.$table2->id.'/summary');

    $response->assertOk()
        ->assertJsonPath('data.table.is_grouped', true)
        ->assertJsonPath('data.table.table_group_id', $group->id)
        ->assertJsonPath('data.active_session.id', $order->id)
        ->assertJsonPath('data.total_bill', 150000)
        ->assertJsonPath('data.unpaid_total', 150000)
        ->assertJsonPath('data.orders_count', 1);
});

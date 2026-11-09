<?php

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\Role as RoleEnum;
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

    $this->kasir = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kasir->assignRole(RoleEnum::Kasir->value);
    $this->kasirToken = outletTokenFor($this->kasir, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);

    $this->kitchen = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->kitchen->assignRole(RoleEnum::Kitchen->value);
    $this->kitchenToken = outletTokenFor($this->kitchen, $this->outlet);
});

it('moves an active session to an available table and broadcasts both changes ([11.9])', function () {
    Event::fake([TableStatusChanged::class]);

    $source = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Ordering,
    ]);
    $target = DiningTable::factory()->for($this->outlet)->create();

    $session = Order::factory()
        ->for($this->outlet)
        ->for($source, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create(['total_amount' => 75_000]);

    $response = withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $target->id,
            'reason' => 'Tamu pindah ke meja dekat jendela',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.table.id', $source->id)
        ->assertJsonPath('data.table.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.target_table.id', $target->id)
        ->assertJsonPath('data.target_table.status', DiningTableStatus::Ordering->value)
        ->assertJsonPath('data.session.id', $session->id)
        ->assertJsonPath('data.session.dining_table_id', $target->id);

    expect($source->fresh()?->status)->toBe(DiningTableStatus::Available)
        ->and($target->fresh()?->status)->toBe(DiningTableStatus::Ordering)
        ->and($session->fresh()?->dining_table_id)->toBe($target->id)
        ->and($session->fresh()?->status)->toBe(OrderStatus::New);

    Event::assertDispatched(
        TableStatusChanged::class,
        fn (TableStatusChanged $event): bool => $event->table->id === $source->id
            && $event->previousStatus === DiningTableStatus::Ordering
            && $event->table->status === DiningTableStatus::Available
            && $event->session?->id === $session->id,
    );

    Event::assertDispatched(
        TableStatusChanged::class,
        fn (TableStatusChanged $event): bool => $event->table->id === $target->id
            && $event->previousStatus === DiningTableStatus::Available
            && $event->table->status === DiningTableStatus::Ordering
            && $event->session?->id === $session->id,
    );
});

it('rejects moving when the source or target is invalid ([11.9])', function () {
    $source = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
    ]);
    $target = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Reserved,
    ]);

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $target->id,
        ])
        ->assertStatus(409);

    $session = Order::factory()
        ->for($this->outlet)
        ->for($source, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $source->id,
        ])
        ->assertStatus(409);

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $target->id,
        ])
        ->assertStatus(409);

    $otherTable = DiningTable::factory()->for($this->outlet)->create();
    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $otherTable->id,
        ])
        ->assertOk();

    expect($session->fresh()?->dining_table_id)->toBe($otherTable->id);
});

it('rejects moving a session from another outlet or a grouped table ([11.9], [11.10])', function () {
    $source = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
    ]);
    $otherOutletTable = DiningTable::factory()->for($this->otherOutlet)->create();

    Order::factory()
        ->for($this->outlet)
        ->for($source, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $otherOutletTable->id,
        ])
        ->assertNotFound();

    $group = TableGroup::factory()->for($this->outlet)->create();
    $groupedTable = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
        'table_group_id' => $group->id,
    ]);
    $target = DiningTable::factory()->for($this->outlet)->create();

    Order::factory()
        ->for($this->outlet)
        ->for($groupedTable, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create(['table_group_id' => $group->id]);

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables/'.$groupedTable->id.'/move', [
            'target_table_id' => $target->id,
        ])
        ->assertStatus(409);

    expect($groupedTable->fresh()?->status)->toBe(DiningTableStatus::Occupied)
        ->and($target->fresh()?->status)->toBe(DiningTableStatus::Available);
});

it('requires orders.edit permission to move a table ([11.9])', function () {
    $source = DiningTable::factory()->for($this->outlet)->create([
        'status' => DiningTableStatus::Occupied,
    ]);
    $target = DiningTable::factory()->for($this->outlet)->create();

    Order::factory()
        ->for($this->outlet)
        ->for($source, 'diningTable')
        ->for($this->kasir, 'openedBy')
        ->newOrder()
        ->create();

    withBearerToken($this, $this->kitchenToken)
        ->postJson('/api/tables/'.$source->id.'/move', [
            'target_table_id' => $target->id,
        ])
        ->assertForbidden();

    expect($source->fresh()?->status)->toBe(DiningTableStatus::Occupied)
        ->and($target->fresh()?->status)->toBe(DiningTableStatus::Available);
});

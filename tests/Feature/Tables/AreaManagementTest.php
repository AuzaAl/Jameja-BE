<?php

use App\Enums\Role as RoleEnum;
use App\Models\Area;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);
});

it('lets admin create list update and delete areas ([06.6])', function () {
    $create = withBearerToken($this, $this->adminToken)
        ->postJson('/api/areas', [
            'name' => 'Indoor',
            'sort_order' => 2,
            'is_active' => true,
        ]);

    $create->assertCreated()
        ->assertJsonPath('data.outlet_id', $this->outlet->id)
        ->assertJsonPath('data.name', 'Indoor')
        ->assertJsonPath('data.sort_order', 2)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.tables_count', 0);

    $areaId = $create->json('data.id');

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/areas')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $areaId)
        ->assertJsonPath('data.0.tables_count', 0);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/areas/'.$areaId)
        ->assertOk()
        ->assertJsonPath('data.id', $areaId)
        ->assertJsonCount(0, 'data.tables');

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/areas/'.$areaId, [
            'name' => 'Indoor Utama',
            'sort_order' => 1,
            'is_active' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Indoor Utama')
        ->assertJsonPath('data.sort_order', 1)
        ->assertJsonPath('data.is_active', false);

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/areas/'.$areaId)
        ->assertOk();

    expect(Area::query()->find($areaId))->toBeNull();
});

it('enforces unique area names per outlet ([06.6])', function () {
    Area::factory()->for($this->outlet)->create(['name' => 'Indoor']);

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/areas', ['name' => 'Indoor'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');

    $otherOutletToken = outletTokenFor($this->admin, $this->otherOutlet);

    withBearerToken($this, $otherOutletToken)
        ->postJson('/api/areas', ['name' => 'Indoor'])
        ->assertCreated()
        ->assertJsonPath('data.outlet_id', $this->otherOutlet->id);
});

it('keeps areas scoped to the active outlet ([06.6])', function () {
    $ownArea = Area::factory()->for($this->outlet)->create();
    $otherArea = Area::factory()->for($this->otherOutlet)->create();

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/areas')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownArea->id);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/areas/'.$otherArea->id)
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/areas/'.$otherArea->id, ['name' => 'Tidak Boleh'])
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/areas/'.$otherArea->id)
        ->assertNotFound();

    expect($otherArea->fresh()?->name)->not->toBe('Tidak Boleh');
});

it('blocks deleting an area that still has tables ([06.6])', function () {
    $area = Area::factory()->for($this->outlet)->create();

    DiningTable::factory()
        ->for($this->outlet)
        ->for($area)
        ->create();

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/areas/'.$area->id)
        ->assertStatus(409);

    expect($area->fresh())->not->toBeNull();
});

it('lets staff view areas but blocks area changes ([06.6])', function () {
    $area = Area::factory()->for($this->outlet)->create();

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/areas')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/areas/'.$area->id)
        ->assertOk();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/areas', ['name' => 'Tidak Boleh'])
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->patchJson('/api/areas/'.$area->id, ['name' => 'Tidak Boleh'])
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->deleteJson('/api/areas/'.$area->id)
        ->assertForbidden();
});

it('requires an active outlet before listing areas ([06.6])', function () {
    $token = $this->admin->createToken('pest')->plainTextToken;

    withBearerToken($this, $token)
        ->getJson('/api/areas')
        ->assertStatus(409)
        ->assertJsonPath('code', 'outlet_required');
});

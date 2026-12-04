<?php

use App\Enums\DiningTableStatus;
use App\Enums\Role as RoleEnum;
use App\Models\Area;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();
    $this->otherOutlet = Outlet::factory()->create();
    $this->area = Area::factory()->for($this->outlet)->create(['name' => 'Indoor']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->waiter = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = outletTokenFor($this->waiter, $this->outlet);
});

it('lets admin create list update and delete dining tables ([06.6])', function () {
    $create = withBearerToken($this, $this->adminToken)
        ->postJson('/api/tables', [
            'code' => 'IND-01',
            'name' => 'Indoor 01',
            'area_id' => $this->area->id,
            'capacity' => 4,
            'is_active' => true,
        ]);

    $create->assertCreated()
        ->assertJsonPath('data.outlet_id', $this->outlet->id)
        ->assertJsonPath('data.area_id', $this->area->id)
        ->assertJsonPath('data.area.id', $this->area->id)
        ->assertJsonPath('data.code', 'IND-01')
        ->assertJsonPath('data.capacity', 4)
        ->assertJsonPath('data.status', DiningTableStatus::Available->value)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.qr_token', fn ($token) => is_string($token) && $token !== '')
        ->assertJsonPath('data.qr_download_url', fn ($url) => is_string($url) && str_contains($url, '/qr.svg'));

    $tableId = $create->json('data.id');

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables?area_id='.$this->area->id.'&search=ind')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $tableId)
        ->assertJsonPath('data.0.area.id', $this->area->id);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables/'.$tableId)
        ->assertOk()
        ->assertJsonPath('data.id', $tableId);

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/tables/'.$tableId, [
            'code' => 'IND-02',
            'area_id' => null,
            'capacity' => 6,
            'is_active' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.code', 'IND-02')
        ->assertJsonPath('data.area_id', null)
        ->assertJsonPath('data.capacity', 6)
        ->assertJsonPath('data.is_active', false);

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/tables/'.$tableId)
        ->assertOk();

    expect(DiningTable::query()->find($tableId))->toBeNull();
});

it('enforces unique table codes per outlet and a valid same-outlet area ([06.6])', function () {
    DiningTable::factory()
        ->for($this->outlet)
        ->for($this->area)
        ->create(['code' => 'IND-01']);

    $otherArea = Area::factory()->for($this->otherOutlet)->create();

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/tables', ['code' => 'IND-01', 'capacity' => 2])
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');

    withBearerToken($this, $this->adminToken)
        ->postJson('/api/tables', [
            'code' => 'IND-02',
            'area_id' => $otherArea->id,
            'capacity' => 2,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('area_id');

    $otherOutletToken = outletTokenFor($this->admin, $this->otherOutlet);

    withBearerToken($this, $otherOutletToken)
        ->postJson('/api/tables', [
            'code' => 'IND-01',
            'area_id' => $otherArea->id,
            'capacity' => 2,
        ])
        ->assertCreated()
        ->assertJsonPath('data.outlet_id', $this->otherOutlet->id);
});

it('keeps dining tables scoped to the active outlet ([06.6])', function () {
    $ownTable = DiningTable::factory()->for($this->outlet)->for($this->area)->create();
    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create();

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownTable->id);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables/'.$otherTable->id)
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/tables/'.$otherTable->id, ['capacity' => 10])
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/tables/'.$otherTable->id)
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables/'.$otherTable->id.'/qr')
        ->assertNotFound();

    expect((int) $otherTable->fresh()?->capacity)->not->toBe(10);
});

it('blocks deleting a table with active or historical orders ([06.6])', function () {
    $activeTable = DiningTable::factory()->for($this->outlet)->for($this->area)->create();
    $historicalTable = DiningTable::factory()->for($this->outlet)->for($this->area)->create();

    Order::factory()
        ->for($this->outlet)
        ->for($activeTable, 'diningTable')
        ->for($this->admin, 'openedBy')
        ->newOrder()
        ->create();

    Order::factory()
        ->for($this->outlet)
        ->for($historicalTable, 'diningTable')
        ->for($this->admin, 'openedBy')
        ->paid()
        ->create();

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/tables/'.$activeTable->id)
        ->assertStatus(409);

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/tables/'.$historicalTable->id)
        ->assertStatus(409);

    expect($activeTable->fresh())->not->toBeNull()
        ->and($historicalTable->fresh())->not->toBeNull();
});

it('lets staff view tables without exposing QR secrets or allowing changes ([06.6])', function () {
    $table = DiningTable::factory()->for($this->outlet)->for($this->area)->create();

    $list = withBearerToken($this, $this->waiterToken)
        ->getJson('/api/tables')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $table->id);

    expect($list->json('data.0'))->not->toHaveKey('qr_token')
        ->and($list->json('data.0'))->not->toHaveKey('qr_payload');

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/tables/'.$table->id)
        ->assertOk();

    withBearerToken($this, $this->waiterToken)
        ->postJson('/api/tables', ['code' => 'IND-99', 'capacity' => 2])
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->patchJson('/api/tables/'.$table->id, ['capacity' => 8])
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->deleteJson('/api/tables/'.$table->id)
        ->assertForbidden();

    withBearerToken($this, $this->waiterToken)
        ->getJson('/api/tables/'.$table->id.'/qr')
        ->assertForbidden();
});

it('generates QR metadata and a downloadable SVG for each table ([06.7])', function () {
    config(['qr.base_url' => 'https://jameja.test/qr']);

    $table = DiningTable::factory()
        ->for($this->outlet)
        ->for($this->area)
        ->create(['code' => 'IND-07']);

    $metadata = withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables/'.$table->id.'/qr');

    $metadata->assertOk()
        ->assertJsonPath('data.table.id', $table->id)
        ->assertJsonPath('data.qr.file_name', 'qr-meja-ind-07.svg')
        ->assertJsonPath('data.qr.payload', function ($payload) use ($table) {
            return is_string($payload)
                && str_starts_with($payload, 'https://jameja.test/qr?')
                && str_contains($payload, 'table=IND-07')
                && str_contains($payload, 'token='.$table->qr_token);
        })
        ->assertJsonPath('data.qr.svg', fn ($svg) => is_string($svg) && str_contains($svg, '<svg'));

    $download = withBearerToken($this, $this->adminToken)
        ->get('/api/tables/'.$table->id.'/qr.svg');

    $download->assertOk()
        ->assertDownload('qr-meja-ind-07.svg');

    expect((string) $download->headers->get('content-type'))->toContain('image/svg+xml')
        ->and((string) $download->getContent())->toContain('<svg');

    withBearerToken($this, $this->adminToken)
        ->get('/api/tables/'.$table->id.'/qr.svg?inline=1')
        ->assertOk()
        ->assertHeader('content-disposition', 'inline; filename="qr-meja-ind-07.svg"');
});

it('generates and persists a QR token for legacy tables without one ([06.7])', function () {
    $table = DiningTable::factory()
        ->for($this->outlet)
        ->for($this->area)
        ->create(['code' => 'IND-08', 'qr_token' => null]);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/tables/'.$table->id.'/qr')
        ->assertOk()
        ->assertJsonPath('data.qr.payload', fn ($payload) => is_string($payload) && str_contains($payload, 'table=IND-08'));

    expect($table->fresh()?->qr_token)->not->toBeNull();
});

it('requires an active outlet before listing tables ([06.6])', function () {
    $token = $this->admin->createToken('pest')->plainTextToken;

    withBearerToken($this, $token)
        ->getJson('/api/tables')
        ->assertStatus(409)
        ->assertJsonPath('code', 'outlet_required');
});

it('persists custom floor layout coordinates for outlet tables and rejects cross-outlet updates', function () {
    $tableA = DiningTable::factory()->for($this->outlet)->for($this->area)->create(['code' => 'IND-10']);
    $tableB = DiningTable::factory()->for($this->outlet)->for($this->area)->create(['code' => 'IND-11']);
    $otherTable = DiningTable::factory()->for($this->otherOutlet)->create(['code' => 'OTH-01']);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/tables/layout', [
            'positions' => [
                ['id' => $tableA->id, 'pos_x' => 320, 'pos_y' => 192],
                ['id' => $tableB->id, 'pos_x' => 544, 'pos_y' => 336],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.0.pos_x', 320)
        ->assertJsonPath('data.0.pos_y', 192);

    expect($tableA->fresh()?->pos_x)->toBe(320)
        ->and($tableA->fresh()?->pos_y)->toBe(192)
        ->and($tableB->fresh()?->pos_x)->toBe(544)
        ->and($tableB->fresh()?->pos_y)->toBe(336);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/tables/layout', [
            'positions' => [
                ['id' => $otherTable->id, 'pos_x' => 100, 'pos_y' => 100],
            ],
        ])
        ->assertStatus(422);

    withBearerToken($this, $this->waiterToken)
        ->putJson('/api/tables/layout', [
            'positions' => [
                ['id' => $tableA->id, 'pos_x' => 100, 'pos_y' => 100],
            ],
        ])
        ->assertForbidden();
});

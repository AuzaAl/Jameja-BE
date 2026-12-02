<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('lists all active outlets for admin', function () {
    Outlet::factory()->count(2)->create();
    Outlet::factory()->create(['is_active' => false]);

    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $admin);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets');

    $response->assertOk()
        ->assertJsonCount(2, 'data');
});

it('lists only the assigned outlet for staff', function () {
    $ownOutlet = Outlet::factory()->create();
    Outlet::factory()->create();

    $kasir = User::factory()->create(['outlet_id' => $ownOutlet->id]);
    $kasir->assignRole(Role::Kasir->value);

    $token = loginTokenFor($this, $kasir);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownOutlet->id);
});

it('lets admin select an outlet and persists it on the token', function () {
    $outlet = Outlet::factory()->create();

    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $admin);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->putJson('/api/auth/outlet', ['outlet_id' => $outlet->id])
        ->assertOk()
        ->assertJsonPath('data.outlet.id', $outlet->id);

    expect((int) PersonalAccessToken::query()->firstOrFail()->outlet_id)->toBe($outlet->id);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.current_outlet.id', $outlet->id)
        ->assertJsonPath('data.requires_outlet_selection', false);
});

it('forbids staff from selecting another outlet', function () {
    $ownOutlet = Outlet::factory()->create();
    $otherOutlet = Outlet::factory()->create();

    $kasir = User::factory()->create(['outlet_id' => $ownOutlet->id]);
    $kasir->assignRole(Role::Kasir->value);

    $token = loginTokenFor($this, $kasir);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->putJson('/api/auth/outlet', ['outlet_id' => $otherOutlet->id])
        ->assertForbidden()
        ->assertJsonPath('code', 'outlet_forbidden');
});

it('enforces the outlet.selected middleware before outlet-scoped endpoints', function () {
    Route::middleware(['auth:sanctum', 'outlet.selected'])
        ->get('/api/test/outlet-scoped', fn () => response()->json(['success' => true]));

    $outlet = Outlet::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $admin);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/test/outlet-scoped')
        ->assertStatus(409)
        ->assertJsonPath('code', 'outlet_required');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->putJson('/api/auth/outlet', ['outlet_id' => $outlet->id])
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/test/outlet-scoped')
        ->assertOk();
});

it('rejects stale token outlet_id after outlet deactivation or role demotion', function () {
    $outletA = Outlet::factory()->create();
    $outletB = Outlet::factory()->create();

    $user = User::factory()->create(['outlet_id' => $outletA->id]);
    $user->assignRole(Role::Admin->value);

    $token = outletTokenFor($user, $outletB);

    $user->syncRoles([Role::Kasir->value]);

    withBearerToken($this, $token)
        ->getJson('/api/orders')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    expect((int) PersonalAccessToken::query()->firstOrFail()->outlet_id)->not->toBe($outletB->id);

    $outletA->forceFill(['is_active' => false])->save();

    withBearerToken($this, $token)
        ->getJson('/api/orders')
        ->assertStatus(409)
        ->assertJsonPath('code', 'outlet_required');
});

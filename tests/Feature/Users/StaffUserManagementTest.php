<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);
});

it('lets admin create list update and deactivate staff accounts ([06.10])', function () {
    $create = withBearerToken($this, $this->adminToken)
        ->postJson('/api/users', [
            'name' => 'Kasir Baru',
            'email' => 'Kasir.Baru@Jameja.test',
            'phone' => '081234567890',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
            'pin' => '4321',
            'role' => Role::Kasir->value,
        ]);

    $create->assertCreated()
        ->assertJsonPath('data.name', 'Kasir Baru')
        ->assertJsonPath('data.email', 'kasir.baru@jameja.test')
        ->assertJsonPath('data.outlet_id', $this->outlet->id)
        ->assertJsonPath('data.roles', [Role::Kasir->value])
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.must_change_password', true)
        ->assertJsonPath('data.has_pin', true);

    $staff = User::query()->where('email', 'kasir.baru@jameja.test')->firstOrFail();

    expect($staff->outlet_id)->toBe($this->outlet->id)
        ->and(Hash::check('rahasia123', $staff->password))->toBeTrue()
        ->and(Hash::check('4321', $staff->pin))->toBeTrue();

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/users?role=kasir&search=kasir.baru')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $staff->id);

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/users/'.$staff->id, [
            'name' => 'Kasir Diperbarui',
            'phone' => '081200000000',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Kasir Diperbarui')
        ->assertJsonPath('data.phone', '081200000000');

    $staff->createToken('staff-device');

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/users/'.$staff->id)
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($staff->fresh()->is_active)->toBeFalse()
        ->and($staff->tokens()->count())->toBe(0);

    $this->postJson('/api/auth/login', [
        'email' => $staff->email,
        'password' => 'rahasia123',
    ])->assertForbidden()
        ->assertJsonPath('code', 'account_inactive');
});

it('assigns and changes staff roles and exposes assignable roles ([06.11])', function () {
    $staff = User::factory()->create([
        'outlet_id' => $this->outlet->id,
    ]);
    $staff->assignRole(Role::Kasir->value);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/users/roles')
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonFragment(['value' => Role::Supervisor->value])
        ->assertJsonFragment(['value' => Role::Kasir->value])
        ->assertJsonMissing(['value' => Role::Admin->value]);

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/users/'.$staff->id.'/role', [
            'role' => Role::Waiter->value,
        ])
        ->assertOk()
        ->assertJsonPath('data.roles', [Role::Waiter->value]);

    expect($staff->fresh()->hasRole(Role::Waiter->value))->toBeTrue()
        ->and($staff->fresh()->hasRole(Role::Kasir->value))->toBeFalse();

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/users/'.$staff->id.'/role', [
            'role' => Role::Admin->value,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('role');
});

it('scopes staff management to the active outlet and blocks non-admin users ([06.10], [06.11])', function () {
    $otherOutlet = Outlet::factory()->create();

    $otherStaff = User::factory()->create([
        'outlet_id' => $otherOutlet->id,
    ]);
    $otherStaff->assignRole(Role::Kasir->value);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/users/'.$otherStaff->id)
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/users/'.$otherStaff->id, ['name' => 'Tidak Boleh'])
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/users/'.$otherStaff->id.'/role', ['role' => Role::Waiter->value])
        ->assertNotFound();

    withBearerToken($this, $this->adminToken)
        ->deleteJson('/api/users/'.$otherStaff->id)
        ->assertNotFound();

    $waiter = User::factory()->create([
        'outlet_id' => $this->outlet->id,
    ]);
    $waiter->assignRole(Role::Waiter->value);
    $waiterToken = outletTokenFor($waiter, $this->outlet);

    withBearerToken($this, $waiterToken)
        ->getJson('/api/users')
        ->assertForbidden();

    withBearerToken($this, $waiterToken)
        ->postJson('/api/users', [
            'name' => 'Tidak Boleh',
            'email' => 'tidak.boleh@jameja.test',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])
        ->assertForbidden();
});

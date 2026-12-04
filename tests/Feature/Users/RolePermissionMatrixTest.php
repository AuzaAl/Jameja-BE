<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->outlet = Outlet::factory()->create();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::Admin->value);
    $this->adminToken = outletTokenFor($this->admin, $this->outlet);

    $this->supervisor = User::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->supervisor->assignRole(Role::Supervisor->value);
    $this->supervisorToken = outletTokenFor($this->supervisor, $this->outlet);
});

it('returns seeded role permissions matrix for admin and supervisor', function () {
    withBearerToken($this, $this->adminToken)
        ->getJson('/api/roles/matrix')
        ->assertOk()
        ->assertJsonCount(6, 'data.roles')
        ->assertJsonCount(count(Permission::cases()), 'data.permissions')
        ->assertJsonPath('data.roles.0.role', Role::Admin->value)
        ->assertJsonPath('data.roles.0.is_immutable', true);

    withBearerToken($this, $this->supervisorToken)
        ->getJson('/api/roles/matrix')
        ->assertOk()
        ->assertJsonCount(6, 'data.roles');
});

it('allows admin to update staff role permissions and immediately enforces them', function () {
    withBearerToken($this, $this->supervisorToken)
        ->getJson('/api/users')
        ->assertOk();

    $supervisorWithoutUsersManage = array_values(array_filter(
        Role::Supervisor->defaultPermissions(),
        fn (string $perm): bool => $perm !== Permission::UsersManage->value,
    ));

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/roles/matrix', [
            'roles' => [
                Role::Supervisor->value => $supervisorWithoutUsersManage,
            ],
        ])
        ->assertOk();

    expect($this->supervisor->fresh()->can(Permission::UsersManage->value))->toBeFalse();

    withBearerToken($this, $this->supervisorToken)
        ->getJson('/api/users')
        ->assertForbidden();

    // Restore via reset endpoint
    withBearerToken($this, $this->adminToken)
        ->postJson('/api/roles/matrix/reset')
        ->assertOk();

    expect($this->supervisor->fresh()->can(Permission::UsersManage->value))->toBeTrue();

    withBearerToken($this, $this->supervisorToken)
        ->getJson('/api/users')
        ->assertOk();
});

it('rejects modifying admin role or invalid permissions and blocks non-admin mutation', function () {
    withBearerToken($this, $this->adminToken)
        ->putJson('/api/roles/matrix', [
            'roles' => [
                Role::Admin->value => [Permission::OrdersView->value],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('roles.admin');

    withBearerToken($this, $this->adminToken)
        ->putJson('/api/roles/matrix', [
            'roles' => [
                Role::Kasir->value => ['nonexistent.permission'],
            ],
        ])
        ->assertUnprocessable();

    withBearerToken($this, $this->supervisorToken)
        ->putJson('/api/roles/matrix', [
            'roles' => [
                Role::Waiter->value => [Permission::OrdersView->value],
            ],
        ])
        ->assertForbidden();

    withBearerToken($this, $this->supervisorToken)
        ->postJson('/api/roles/matrix/reset')
        ->assertForbidden();
});

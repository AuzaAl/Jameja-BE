<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('locks an idle session and allows unlocking with password', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $user);

    $this->travel(16)->minutes();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets')
        ->assertStatus(423)
        ->assertJsonPath('code', 'session_locked');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.session_locked', true);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/unlock', ['password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.locked', false);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets')
        ->assertOk();
});

it('rejects an unlock attempt with the wrong password', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $user);

    $this->travel(16)->minutes();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/unlock', ['password' => 'wrong-password'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');
});

it('allows kasir to unlock with a PIN', function () {
    $outlet = Outlet::factory()->create();
    $user = User::factory()->withPin('1234')->create(['outlet_id' => $outlet->id]);
    $user->assignRole(Role::Kasir->value);

    $token = loginTokenFor($this, $user);

    $this->travel(16)->minutes();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/unlock', ['pin' => '1234'])
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets')
        ->assertOk();
});

it('revokes the current token on logout', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $user);

    expect(PersonalAccessToken::query()->count())->toBe(1);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/logout')
        ->assertOk();

    expect(PersonalAccessToken::query()->count())->toBe(0);

    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/auth/me')
        ->assertUnauthorized();
});

it('rejects inactive accounts and locks repeated wrong unlock passwords', function () {
    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $admin);

    $this->travel(16)->minutes();

    withBearerToken($this, $token)
        ->postJson('/api/auth/unlock', ['pin' => '1234'])
        ->assertForbidden()
        ->assertJsonPath('code', 'pin_not_allowed');

    for ($attempt = 0; $attempt < 4; $attempt++) {
        withBearerToken($this, $token)
            ->postJson('/api/auth/unlock', ['password' => 'wrong-password'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_credentials');
    }

    withBearerToken($this, $token)
        ->postJson('/api/auth/unlock', ['password' => 'wrong-password'])
        ->assertStatus(423)
        ->assertJsonPath('code', 'unlock_locked');

    $admin->forceFill(['is_active' => false])->save();

    withBearerToken($this, $token)
        ->postJson('/api/auth/unlock', ['password' => 'password'])
        ->assertForbidden()
        ->assertJsonPath('code', 'account_inactive');
});

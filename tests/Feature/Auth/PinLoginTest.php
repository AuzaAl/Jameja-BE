<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('logs in kasir with email and PIN', function () {
    $outlet = Outlet::factory()->create();
    $user = User::factory()->withPin('1234')->create(['outlet_id' => $outlet->id]);
    $user->assignRole(Role::Kasir->value);

    $response = $this->postJson('/api/auth/login-pin', [
        'email' => $user->email,
        'pin' => '1234',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.user.email', $user->email)
        ->assertJsonPath('data.user.roles', [Role::Kasir->value])
        ->assertJsonPath('data.current_outlet.id', $outlet->id);

    expect($user->fresh()->pin_failed_attempts)->toBe(0)
        ->and($user->fresh()->pin_locked_until)->toBeNull();
});

it('rejects PIN login for roles other than kasir and waiter', function () {
    $user = User::factory()->withPin('1234')->create();
    $user->assignRole(Role::Admin->value);

    $this->postJson('/api/auth/login-pin', [
        'email' => $user->email,
        'pin' => '1234',
    ])->assertForbidden()
        ->assertJsonPath('code', 'pin_not_allowed');
});

it('locks the PIN temporarily after five wrong attempts', function () {
    $user = User::factory()->withPin('1234')->create();
    $user->assignRole(Role::Kasir->value);

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $this->postJson('/api/auth/login-pin', [
            'email' => $user->email,
            'pin' => '9999',
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_pin');
    }

    $this->postJson('/api/auth/login-pin', [
        'email' => $user->email,
        'pin' => '9999',
    ])->assertStatus(423)
        ->assertJsonPath('code', 'pin_locked');

    $user->refresh();

    expect($user->pin_failed_attempts)->toBe(5)
        ->and($user->isPinLocked())->toBeTrue();
});

it('accepts the correct PIN after the temporary lock expires', function () {
    $user = User::factory()->withPin('1234')->create([
        'pin_failed_attempts' => 5,
        'pin_locked_until' => now()->subMinute(),
    ]);
    $user->assignRole(Role::Kasir->value);

    $this->postJson('/api/auth/login-pin', [
        'email' => $user->email,
        'pin' => '1234',
    ])->assertOk();

    expect($user->fresh()->pin_failed_attempts)->toBe(0)
        ->and($user->fresh()->pin_locked_until)->toBeNull();
});

it('verifies supervisor PIN for sensitive action authorization', function () {
    $outlet = Outlet::factory()->create();

    $supervisor = User::factory()->withPin('654321')->create(['outlet_id' => $outlet->id]);
    $supervisor->assignRole(Role::Supervisor->value);

    $kasir = User::factory()->withPin('1234')->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(Role::Kasir->value);

    $token = $kasir->createToken('test', ['*'])->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/verify-pin', ['pin' => '654321'])
        ->assertOk()
        ->assertJsonPath('data.authorized', true)
        ->assertJsonPath('data.authorizer.id', $supervisor->id);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/verify-pin', ['pin' => '1234'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_pin');
});

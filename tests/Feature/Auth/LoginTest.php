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

it('logs in staff with email and password and returns roles', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $response = $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'pest',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.email', $user->email)
        ->assertJsonPath('data.user.roles', [Role::Admin->value])
        ->assertJsonPath('data.requires_outlet_selection', true)
        ->assertJsonPath('data.current_outlet', null)
        ->assertJsonPath('data.must_change_password', false);

    expect($response->json('data.token'))->toBeString()->not->toBeEmpty();

    $token = PersonalAccessToken::query()->firstOrFail();

    expect((int) $token->tokenable_id)->toBe($user->id)
        ->and($token->last_activity_at)->not->toBeNull()
        ->and($token->outlet_id)->toBeNull();
});

it('auto selects the assigned outlet on login', function () {
    $outlet = Outlet::factory()->create();
    $user = User::factory()->create(['outlet_id' => $outlet->id]);
    $user->assignRole(Role::Kasir->value);

    $response = $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.current_outlet.id', $outlet->id)
        ->assertJsonPath('data.requires_outlet_selection', false);

    expect((int) PersonalAccessToken::query()->firstOrFail()->outlet_id)->toBe($outlet->id);
});

it('rejects invalid credentials without revealing the account', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');

    $this->postJson('/api/auth/login', [
        'email' => 'missing@jameja.test',
        'password' => 'wrong-password',
    ])->assertUnauthorized()
        ->assertJsonPath('code', 'invalid_credentials');
});

it('rejects an inactive account with valid credentials', function () {
    $user = User::factory()->create(['is_active' => false]);
    $user->assignRole(Role::Admin->value);

    $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertForbidden()
        ->assertJsonPath('code', 'account_inactive');
});

it('rate limits repeated login attempts', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Admin->value);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnauthorized();
    }

    $this->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertStatus(429);
});

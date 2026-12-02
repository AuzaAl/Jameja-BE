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
});

it('blocks business endpoints until the password is changed', function () {
    $outlet = Outlet::factory()->create();
    $user = User::factory()->mustChangePassword()->create(['outlet_id' => $outlet->id]);
    $user->assignRole(Role::Kasir->value);

    $token = loginTokenFor($this, $user);
    $user->createToken('other-device');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets')
        ->assertForbidden()
        ->assertJsonPath('code', 'password_change_required');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/user')
        ->assertForbidden()
        ->assertJsonPath('code', 'password_change_required');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/change-password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk()
        ->assertJsonPath('data.user.must_change_password', false);

    expect(Hash::check('new-password', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->must_change_password)->toBeFalse()
        ->and($user->tokens()->count())->toBe(1);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/outlets')
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/user')
        ->assertOk();
});

it('rejects a wrong current password', function () {
    $user = User::factory()->mustChangePassword()->create();
    $user->assignRole(Role::Admin->value);

    $token = loginTokenFor($this, $user);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/auth/change-password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertStatus(422)
        ->assertJsonValidationErrors('current_password');
});

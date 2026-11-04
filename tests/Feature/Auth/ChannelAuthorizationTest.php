<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

/**
 * @return callable(User, int|string): bool
 */
function channelCallback(string $pattern): callable
{
    $callback = Broadcast::connection()->getChannels()->get($pattern);

    expect($callback)->toBeCallable();

    return $callback;
}

it('requires authentication for broadcasting auth', function () {
    $this->postJson('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-outlet.1.kds.kitchen',
    ])->assertUnauthorized();
});

it('authorizes the kitchen and bar channels by role and outlet', function () {
    $outlet = Outlet::factory()->create();
    $otherOutlet = Outlet::factory()->create();

    $kitchen = User::factory()->create(['outlet_id' => $outlet->id]);
    $kitchen->assignRole(Role::Kitchen->value);

    $bar = User::factory()->create(['outlet_id' => $outlet->id]);
    $bar->assignRole(Role::Bar->value);

    $kitchenChannel = channelCallback('outlet.{outletId}.kds.kitchen');
    $barChannel = channelCallback('outlet.{outletId}.kds.bar');

    expect($kitchenChannel($kitchen, $outlet->id))->toBeTrue()
        ->and($kitchenChannel($kitchen, $otherOutlet->id))->toBeFalse()
        ->and($kitchenChannel($bar, $outlet->id))->toBeFalse()
        ->and($barChannel($bar, $outlet->id))->toBeTrue()
        ->and($barChannel($kitchen, $outlet->id))->toBeFalse();
});

it('authorizes table and order channels for kasir and waiter', function () {
    $outlet = Outlet::factory()->create();

    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(Role::Kasir->value);

    $waiter = User::factory()->create(['outlet_id' => $outlet->id]);
    $waiter->assignRole(Role::Waiter->value);

    $tablesChannel = channelCallback('outlet.{outletId}.tables');
    $ordersChannel = channelCallback('outlet.{outletId}.orders');
    $cashierChannel = channelCallback('outlet.{outletId}.cashier');
    $waiterChannel = channelCallback('outlet.{outletId}.waiter');

    expect($tablesChannel($kasir, $outlet->id))->toBeTrue()
        ->and($tablesChannel($waiter, $outlet->id))->toBeTrue()
        ->and($ordersChannel($kasir, $outlet->id))->toBeTrue()
        ->and($ordersChannel($waiter, $outlet->id))->toBeTrue()
        ->and($cashierChannel($kasir, $outlet->id))->toBeTrue()
        ->and($cashierChannel($waiter, $outlet->id))->toBeFalse()
        ->and($waiterChannel($waiter, $outlet->id))->toBeTrue()
        ->and($waiterChannel($kasir, $outlet->id))->toBeFalse();
});

it('lets admin access every outlet channel and blocks staff from other outlets', function () {
    $outlet = Outlet::factory()->create();
    $otherOutlet = Outlet::factory()->create();

    $admin = User::factory()->create();
    $admin->assignRole(Role::Admin->value);

    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(Role::Kasir->value);

    $tablesChannel = channelCallback('outlet.{outletId}.tables');
    $cashierChannel = channelCallback('outlet.{outletId}.cashier');
    $waiterChannel = channelCallback('outlet.{outletId}.waiter');

    expect($tablesChannel($admin, $otherOutlet->id))->toBeTrue()
        ->and($tablesChannel($kasir, $otherOutlet->id))->toBeFalse()
        ->and($cashierChannel($admin, $otherOutlet->id))->toBeTrue()
        ->and($cashierChannel($kasir, $otherOutlet->id))->toBeFalse()
        ->and($waiterChannel($admin, $otherOutlet->id))->toBeTrue()
        ->and($waiterChannel($kasir, $otherOutlet->id))->toBeFalse();
});

it('authorizes broadcasting auth endpoint with bearer token without csrf mismatch', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => '12345',
    ]);
    require base_path('routes/channels.php');

    $outlet = Outlet::factory()->create();
    $kasir = User::factory()->create(['outlet_id' => $outlet->id]);
    $kasir->assignRole(Role::Kasir->value);

    $token = $kasir->createToken('test')->plainTextToken;

    $res = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-outlet.'.$outlet->id.'.tables',
        ]);

    $res->assertOk()
        ->assertJsonStructure(['auth']);
});

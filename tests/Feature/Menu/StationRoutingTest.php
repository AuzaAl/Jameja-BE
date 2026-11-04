<?php

use App\Enums\Role;
use App\Enums\Station;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::Admin->value);
    $this->adminToken = $this->admin->createToken('test')->plainTextToken;

    $this->waiter = User::factory()->create();
    $this->waiter->assignRole(Role::Waiter->value);
    $this->waiterToken = $this->waiter->createToken('test')->plainTextToken;
});

it('routes menu items to a station based on their category automatically ([06.14])', function () {
    $food = MenuCategory::factory()->create([
        'name' => 'Makanan',
        'slug' => 'makanan',
        'station' => Station::Kitchen,
    ]);

    $drink = MenuCategory::factory()->create([
        'name' => 'Minuman',
        'slug' => 'minuman',
        'station' => Station::Bar,
    ]);

    $foodMenu = Menu::factory()->for($food, 'category')->create([
        'name' => 'Nasi Goreng',
        'station' => Station::Bar,
    ]);

    expect($foodMenu->fresh()->station)->toBe(Station::Kitchen);

    $create = withBearerToken($this, $this->adminToken)
        ->postJson('/api/menus', [
            'menu_category_id' => $drink->id,
            'name' => 'Es Teh',
            'price' => 8000,
            'station' => Station::Kitchen,
        ]);

    $create->assertCreated()
        ->assertJsonPath('data.station', Station::Bar->value)
        ->assertJsonPath('data.station_label', Station::Bar->label());

    withBearerToken($this, $this->adminToken)
        ->patchJson('/api/menu-categories/'.$food->id, [
            'station' => Station::Bar->value,
        ])
        ->assertOk()
        ->assertJsonPath('data.station', Station::Bar->value);

    expect($foodMenu->fresh()->station)->toBe(Station::Bar);
});

it('lets admin list and reassign menu categories between stations ([06.13])', function () {
    $food = MenuCategory::factory()->create([
        'name' => 'Makanan',
        'station' => Station::Kitchen,
    ]);
    $drink = MenuCategory::factory()->create([
        'name' => 'Minuman',
        'station' => Station::Bar,
    ]);

    Menu::factory()->for($food, 'category')->create();
    Menu::factory()->for($drink, 'category')->create();

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/stations')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['value' => Station::Kitchen->value])
        ->assertJsonFragment(['value' => Station::Bar->value]);

    $response = withBearerToken($this, $this->adminToken)
        ->putJson('/api/stations/bar', [
            'menu_category_ids' => [$food->id, $drink->id],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.value', Station::Bar->value)
        ->assertJsonPath('data.categories_count', 2)
        ->assertJsonPath('data.menus_count', 2);

    expect($food->fresh()->station)->toBe(Station::Bar)
        ->and($drink->fresh()->station)->toBe(Station::Bar)
        ->and(Menu::query()->where('station', Station::Bar->value)->count())->toBe(2);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/stations/bar')
        ->assertOk()
        ->assertJsonPath('data.categories_count', 2);

    withBearerToken($this, $this->adminToken)
        ->getJson('/api/stations/unknown')
        ->assertNotFound();

    withBearerToken($this, $this->waiterToken)
        ->putJson('/api/stations/bar', [
            'menu_category_ids' => [$food->id],
        ])
        ->assertForbidden();
});

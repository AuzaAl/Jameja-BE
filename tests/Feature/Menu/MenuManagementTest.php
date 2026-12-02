<?php

use App\Enums\Role as RoleEnum;
use App\Enums\Station;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::Admin->value);
    $this->adminToken = $this->admin->createToken('test')->plainTextToken;

    $this->waiter = User::factory()->create();
    $this->waiter->assignRole(RoleEnum::Waiter->value);
    $this->waiterToken = $this->waiter->createToken('test')->plainTextToken;
});

function withMenuToken(mixed $test, string $token): mixed
{
    app('auth')->forgetGuards();

    return $test->withHeader('Authorization', 'Bearer '.$token);
}

function fakeMenuPhoto(string $name = 'menu.png'): UploadedFile
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

    return UploadedFile::fake()->createWithContent($name, $png);
}

it('lets admin create list update and delete menus ([06.1])', function () {
    $category = MenuCategory::factory()->create();

    $create = withMenuToken($this, $this->adminToken)
        ->postJson('/api/menus', [
            'menu_category_id' => $category->id,
            'name' => 'Nasi Goreng Kampung',
            'description' => 'Nasi goreng dengan ikan asin.',
            'price' => 32000,
            'station' => Station::Kitchen->value,
            'is_available' => true,
        ]);

    $create->assertCreated()
        ->assertJsonPath('data.name', 'Nasi Goreng Kampung')
        ->assertJsonPath('data.price', 32000)
        ->assertJsonPath('data.station', Station::Kitchen->value)
        ->assertJsonPath('data.is_available', true)
        ->assertJsonPath('data.is_sold_out', false)
        ->assertJsonPath('data.category.id', $category->id);

    $menuId = $create->json('data.id');

    withMenuToken($this, $this->adminToken)
        ->getJson('/api/menus?category_id='.$category->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $menuId);

    withMenuToken($this, $this->adminToken)
        ->getJson('/api/menus?search=nasi')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $menuId);

    withMenuToken($this, $this->adminToken)
        ->getJson('/api/menus/'.$menuId)
        ->assertOk()
        ->assertJsonPath('data.id', $menuId);

    withMenuToken($this, $this->adminToken)
        ->patchJson('/api/menus/'.$menuId, [
            'price' => 35000,
            'is_available' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.price', 35000)
        ->assertJsonPath('data.is_available', false)
        ->assertJsonPath('data.is_sold_out', true);

    withMenuToken($this, $this->adminToken)
        ->deleteJson('/api/menus/'.$menuId)
        ->assertOk();

    expect(Menu::query()->find($menuId))->toBeNull();
});

it('enforces unique menu names inside a category ([06.1])', function () {
    $category = MenuCategory::factory()->create();
    $otherCategory = MenuCategory::factory()->create();

    Menu::factory()->for($category, 'category')->create(['name' => 'Es Teh']);

    withMenuToken($this, $this->adminToken)
        ->postJson('/api/menus', [
            'menu_category_id' => $category->id,
            'name' => 'Es Teh',
            'price' => 8000,
            'station' => Station::Bar->value,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');

    withMenuToken($this, $this->adminToken)
        ->postJson('/api/menus', [
            'menu_category_id' => $otherCategory->id,
            'name' => 'Es Teh',
            'price' => 8000,
            'station' => Station::Bar->value,
        ])
        ->assertCreated();
});

it('lets staff view menus but blocks menu changes ([06.1])', function () {
    $menu = Menu::factory()->create();

    withMenuToken($this, $this->waiterToken)
        ->getJson('/api/menus')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    withMenuToken($this, $this->waiterToken)
        ->getJson('/api/menus/'.$menu->id)
        ->assertOk();

    withMenuToken($this, $this->waiterToken)
        ->postJson('/api/menus', [
            'menu_category_id' => $menu->menu_category_id,
            'name' => 'Menu Baru',
            'price' => 10000,
            'station' => Station::Kitchen->value,
        ])
        ->assertForbidden();

    withMenuToken($this, $this->waiterToken)
        ->patchJson('/api/menus/'.$menu->id, ['price' => 12000])
        ->assertForbidden();

    withMenuToken($this, $this->waiterToken)
        ->deleteJson('/api/menus/'.$menu->id)
        ->assertForbidden();
});

it('uploads replaces and deletes menu photos on the cloud disk ([06.3])', function () {
    Storage::fake('s3');
    config(['filesystems.menu_disk' => 's3']);

    $menu = Menu::factory()->create();

    $upload = withMenuToken($this, $this->adminToken)
        ->post('/api/menus/'.$menu->id.'/photo', [
            'photo' => fakeMenuPhoto(),
        ]);

    $upload->assertOk()
        ->assertJsonPath('data.photo_path', fn ($path) => is_string($path) && str_starts_with($path, 'menus/'.$menu->id.'/'));

    $firstPath = $upload->json('data.photo_path');
    Storage::disk('s3')->assertExists($firstPath);

    $replace = withMenuToken($this, $this->adminToken)
        ->post('/api/menus/'.$menu->id.'/photo', [
            'photo' => fakeMenuPhoto('menu-baru.png'),
        ]);

    $replace->assertOk();
    $secondPath = $replace->json('data.photo_path');

    Storage::disk('s3')->assertMissing($firstPath);
    Storage::disk('s3')->assertExists($secondPath);

    withMenuToken($this, $this->adminToken)
        ->deleteJson('/api/menus/'.$menu->id.'/photo')
        ->assertOk()
        ->assertJsonPath('data.photo_path', null);

    Storage::disk('s3')->assertMissing($secondPath);
});

it('rejects non-image menu photo uploads and removes photos with the menu ([06.3])', function () {
    Storage::fake('s3');
    config(['filesystems.menu_disk' => 's3']);

    $menu = Menu::factory()->create();

    withMenuToken($this, $this->adminToken)
        ->post('/api/menus/'.$menu->id.'/photo', [
            'photo' => UploadedFile::fake()->createWithContent('menu.txt', 'bukan gambar'),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('photo');

    $upload = withMenuToken($this, $this->adminToken)
        ->post('/api/menus/'.$menu->id.'/photo', [
            'photo' => fakeMenuPhoto(),
        ])
        ->assertOk();

    $path = $upload->json('data.photo_path');

    withMenuToken($this, $this->adminToken)
        ->deleteJson('/api/menus/'.$menu->id)
        ->assertOk();

    Storage::disk('s3')->assertMissing($path);
});

it('blocks supervisor from editing global catalog/prices while letting staff toggle stock availability', function () {
    $category = MenuCategory::factory()->create();
    $menu = Menu::factory()->for($category, 'category')->create([
        'price' => 25_000,
        'is_available' => true,
    ]);

    $supervisor = User::factory()->create();
    $supervisor->assignRole(RoleEnum::Supervisor->value);
    $supervisorToken = $supervisor->createToken('test')->plainTextToken;

    $kasir = User::factory()->create();
    $kasir->assignRole(RoleEnum::Kasir->value);
    $kasirToken = $kasir->createToken('test')->plainTextToken;

    withMenuToken($this, $supervisorToken)
        ->postJson('/api/menus', [
            'menu_category_id' => $category->id,
            'name' => 'GlobalTamper',
            'price' => 1000,
        ])
        ->assertForbidden();

    withMenuToken($this, $supervisorToken)
        ->patchJson('/api/menus/'.$menu->id, ['price' => 1000])
        ->assertForbidden();

    withMenuToken($this, $supervisorToken)
        ->deleteJson('/api/menus/'.$menu->id)
        ->assertForbidden();

    withMenuToken($this, $this->waiterToken)
        ->patchJson('/api/menus/'.$menu->id.'/availability', ['is_available' => false])
        ->assertForbidden();

    withMenuToken($this, $supervisorToken)
        ->patchJson('/api/menus/'.$menu->id.'/availability', ['is_available' => false])
        ->assertOk()
        ->assertJsonPath('data.is_available', false);

    withMenuToken($this, $kasirToken)
        ->patchJson('/api/menus/'.$menu->id.'/availability', ['is_available' => true])
        ->assertOk()
        ->assertJsonPath('data.is_available', true);
});

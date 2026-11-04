<?php

use App\Enums\Role as RoleEnum;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

function withCategoryToken(mixed $test, string $token): mixed
{
    app('auth')->forgetGuards();

    return $test->withHeader('Authorization', 'Bearer '.$token);
}

it('lets admin create list update and delete menu categories ([06.2])', function () {
    $create = withCategoryToken($this, $this->adminToken)
        ->postJson('/api/menu-categories', [
            'name' => 'Minuman Spesial',
            'sort_order' => 2,
            'is_active' => true,
        ]);

    $create->assertCreated()
        ->assertJsonPath('data.name', 'Minuman Spesial')
        ->assertJsonPath('data.slug', 'minuman-spesial')
        ->assertJsonPath('data.is_active', true);

    $categoryId = $create->json('data.id');

    withCategoryToken($this, $this->adminToken)
        ->getJson('/api/menu-categories')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $categoryId)
        ->assertJsonPath('data.0.menus_count', 0);

    withCategoryToken($this, $this->adminToken)
        ->patchJson('/api/menu-categories/'.$categoryId, [
            'name' => 'Minuman Dingin',
            'sort_order' => 3,
            'is_active' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.slug', 'minuman-dingin')
        ->assertJsonPath('data.sort_order', 3)
        ->assertJsonPath('data.is_active', false);

    withCategoryToken($this, $this->adminToken)
        ->deleteJson('/api/menu-categories/'.$categoryId)
        ->assertOk();

    expect(MenuCategory::query()->find($categoryId))->toBeNull();
});

it('generates unique slugs when category names collide ([06.2])', function () {
    withCategoryToken($this, $this->adminToken)
        ->postJson('/api/menu-categories', ['name' => 'Camilan'])
        ->assertCreated()
        ->assertJsonPath('data.slug', 'camilan');

    withCategoryToken($this, $this->adminToken)
        ->postJson('/api/menu-categories', ['name' => 'Camilan'])
        ->assertCreated()
        ->assertJsonPath('data.slug', 'camilan-2');
});

it('blocks deleting a category that still has menus ([06.2])', function () {
    $category = MenuCategory::factory()->create();
    Menu::factory()->for($category, 'category')->create();

    withCategoryToken($this, $this->adminToken)
        ->deleteJson('/api/menu-categories/'.$category->id)
        ->assertStatus(409);

    expect($category->fresh())->not->toBeNull();
});

it('lets staff view categories but blocks category changes ([06.2])', function () {
    $category = MenuCategory::factory()->create();

    withCategoryToken($this, $this->waiterToken)
        ->getJson('/api/menu-categories')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    withCategoryToken($this, $this->waiterToken)
        ->getJson('/api/menu-categories/'.$category->id)
        ->assertOk();

    withCategoryToken($this, $this->waiterToken)
        ->postJson('/api/menu-categories', ['name' => 'Tidak Boleh'])
        ->assertForbidden();

    withCategoryToken($this, $this->waiterToken)
        ->patchJson('/api/menu-categories/'.$category->id, ['name' => 'Tidak Boleh'])
        ->assertForbidden();

    withCategoryToken($this, $this->waiterToken)
        ->deleteJson('/api/menu-categories/'.$category->id)
        ->assertForbidden();
});

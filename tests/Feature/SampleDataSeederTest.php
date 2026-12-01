<?php

use App\Enums\DiningTableStatus;
use App\Enums\Role;
use App\Enums\Station;
use App\Models\Area;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role as SpatieRole;

uses(RefreshDatabase::class);

it('seeds two outlets with areas and dining tables', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Outlet::count())->toBe(2)
        ->and(Area::count())->toBe(6)
        ->and(DiningTable::count())->toBe(16)
        ->and(DiningTable::where('status', DiningTableStatus::Available->value)->count())->toBe(16);

    $table = DiningTable::where('code', 'IND-01')->firstOrFail();

    expect($table->area)->not->toBeNull()
        ->and($table->area->outlet->is($table->outlet))->toBeTrue()
        ->and($table->qr_token)->not->toBeNull();
});

it('seeds global menu categories and routes items to the correct station', function () {
    $this->seed(DatabaseSeeder::class);

    expect(MenuCategory::count())->toBe(3)
        ->and(Menu::count())->toBe(12)
        ->and(Menu::where('station', Station::Kitchen->value)->count())->toBe(6)
        ->and(Menu::where('station', Station::Bar->value)->count())->toBe(6);

    $minuman = MenuCategory::where('slug', 'minuman')->firstOrFail();
    $makanan = MenuCategory::where('slug', 'makanan')->firstOrFail();

    expect($minuman->station)->toBe(Station::Bar)
        ->and($makanan->station)->toBe(Station::Kitchen)
        ->and($minuman->menus()->where('station', Station::Bar->value)->count())->toBe(6)
        ->and($makanan->menus()->where('station', Station::Kitchen->value)->count())->toBe(4);
});

it('seeds one account per role at each outlet', function () {
    $this->seed(DatabaseSeeder::class);

    expect(SpatieRole::count())->toBe(6)
        ->and(User::count())->toBe(11);

    foreach (Role::cases() as $role) {
        expect(SpatieRole::where('name', $role->value)->exists())->toBeTrue();
    }

    expect(User::role(Role::Kasir->value)->count())->toBe(3)
        ->and(User::role(Role::Supervisor->value)->count())->toBe(1)
        ->and(User::role(Role::Waiter->value)->count())->toBe(2)
        ->and(User::role(Role::Kitchen->value)->count())->toBe(2)
        ->and(User::role(Role::Bar->value)->count())->toBe(2)
        ->and(User::role(Role::Admin->value)->count())->toBe(1);

    $admin = User::where('email', 'admin@jameja.test')->firstOrFail();
    $kasir = User::where('email', 'kasir.pusat@jameja.test')->firstOrFail();
    $newKasir = User::where('email', 'baru.pusat@jameja.test')->firstOrFail();

    expect($admin->outlet_id)->toBeNull()
        ->and($kasir->outlet_id)->not->toBeNull()
        ->and($kasir->hasRole(Role::Kasir->value))->toBeTrue()
        ->and(Hash::check('password', $kasir->password))->toBeTrue()
        ->and(Hash::check('1234', $kasir->pin))->toBeTrue()
        ->and($kasir->must_change_password)->toBeFalse()
        ->and($newKasir->must_change_password)->toBeTrue();
});

it('is idempotent when seeded multiple times', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(Outlet::count())->toBe(2)
        ->and(Area::count())->toBe(6)
        ->and(DiningTable::count())->toBe(16)
        ->and(MenuCategory::count())->toBe(3)
        ->and(Menu::count())->toBe(12)
        ->and(SpatieRole::count())->toBe(6)
        ->and(User::count())->toBe(11);
});

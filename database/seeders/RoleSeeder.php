<?php

namespace Database\Seeders;

use App\Enums\Permission as PermissionEnum;
use App\Enums\Role as RoleEnum;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    /**
     * Seed application roles and granular permissions.
     */
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // 1. Seed all granular permissions
        foreach (PermissionEnum::cases() as $permission) {
            Permission::findOrCreate($permission->value, 'web');
        }

        // Clear cache so syncPermissions sees the newly created permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // 2. Create roles and synchronize default permissions
        foreach (RoleEnum::cases() as $role) {
            $roleModel = Role::findOrCreate($role->value, 'web');
            $roleModel->syncPermissions($role->defaultPermissions());
        }
    }
}

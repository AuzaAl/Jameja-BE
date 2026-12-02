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

        // 2. Define role-to-permission mapping
        $rolePermissions = [
            RoleEnum::Admin->value => PermissionEnum::values(),

            RoleEnum::Supervisor->value => [
                PermissionEnum::OrdersView->value,
                PermissionEnum::OrdersCreate->value,
                PermissionEnum::OrdersEdit->value,
                PermissionEnum::OrdersCancel->value,
                PermissionEnum::OrdersVoid->value,
                PermissionEnum::OrdersDiscount->value,
                PermissionEnum::TablesView->value,
                PermissionEnum::TablesManage->value,
                PermissionEnum::TablesClose->value,
                PermissionEnum::PaymentsProcess->value,
                PermissionEnum::PaymentsRefund->value,
                PermissionEnum::KdsKitchenView->value,
                PermissionEnum::KdsKitchenUpdate->value,
                PermissionEnum::KdsBarView->value,
                PermissionEnum::KdsBarUpdate->value,
                PermissionEnum::MenuView->value,
                PermissionEnum::MenuToggleAvailability->value,
                PermissionEnum::ReportsView->value,
                PermissionEnum::UsersManage->value,
                PermissionEnum::AuditView->value,
            ],

            RoleEnum::Kasir->value => [
                PermissionEnum::OrdersView->value,
                PermissionEnum::OrdersCreate->value,
                PermissionEnum::OrdersEdit->value,
                PermissionEnum::OrdersCancel->value,
                PermissionEnum::OrdersDiscount->value, // Sensitive action
                PermissionEnum::TablesView->value,
                PermissionEnum::TablesClose->value,    // Sensitive action
                PermissionEnum::PaymentsProcess->value,
                PermissionEnum::MenuView->value,
                PermissionEnum::MenuToggleAvailability->value,
                PermissionEnum::ReportsView->value,
            ],

            RoleEnum::Waiter->value => [
                PermissionEnum::OrdersView->value,
                PermissionEnum::OrdersCreate->value,
                PermissionEnum::OrdersEdit->value,
                PermissionEnum::TablesView->value,
                PermissionEnum::MenuView->value,
            ],

            RoleEnum::Kitchen->value => [
                PermissionEnum::KdsKitchenView->value,
                PermissionEnum::KdsKitchenUpdate->value,
                PermissionEnum::MenuView->value,
                PermissionEnum::MenuToggleAvailability->value,
            ],

            RoleEnum::Bar->value => [
                PermissionEnum::KdsBarView->value,
                PermissionEnum::KdsBarUpdate->value,
                PermissionEnum::MenuView->value,
                PermissionEnum::MenuToggleAvailability->value,
            ],
        ];

        // 3. Create roles and synchronize permissions
        foreach (RoleEnum::cases() as $role) {
            $roleModel = Role::findOrCreate($role->value, 'web');
            $roleModel->syncPermissions($rolePermissions[$role->value]);
        }
    }
}

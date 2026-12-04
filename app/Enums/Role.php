<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Supervisor = 'supervisor';
    case Kasir = 'kasir';
    case Waiter = 'waiter';
    case Kitchen = 'kitchen';
    case Bar = 'bar';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Supervisor => 'Supervisor',
            self::Kasir => 'Kasir',
            self::Waiter => 'Waiter',
            self::Kitchen => 'Dapur',
            self::Bar => 'Bar',
        };
    }

    /**
     * Hak akses bawaan tiap role (sumber tunggal seeder & reset default).
     *
     * @return array<int, string>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::Admin => Permission::values(),
            self::Supervisor => [
                Permission::OrdersView->value,
                Permission::OrdersCreate->value,
                Permission::OrdersEdit->value,
                Permission::OrdersCancel->value,
                Permission::OrdersVoid->value,
                Permission::OrdersDiscount->value,
                Permission::TablesView->value,
                Permission::TablesManage->value,
                Permission::TablesClose->value,
                Permission::PaymentsProcess->value,
                Permission::PaymentsRefund->value,
                Permission::KdsKitchenView->value,
                Permission::KdsKitchenUpdate->value,
                Permission::KdsBarView->value,
                Permission::KdsBarUpdate->value,
                Permission::MenuView->value,
                Permission::MenuToggleAvailability->value,
                Permission::ReportsView->value,
                Permission::UsersManage->value,
                Permission::AuditView->value,
            ],
            self::Kasir => [
                Permission::OrdersView->value,
                Permission::OrdersCreate->value,
                Permission::OrdersEdit->value,
                Permission::OrdersCancel->value,
                Permission::OrdersDiscount->value,
                Permission::TablesView->value,
                Permission::TablesClose->value,
                Permission::PaymentsProcess->value,
                Permission::MenuView->value,
                Permission::MenuToggleAvailability->value,
                Permission::ReportsView->value,
            ],
            self::Waiter => [
                Permission::OrdersView->value,
                Permission::OrdersCreate->value,
                Permission::OrdersEdit->value,
                Permission::TablesView->value,
                Permission::MenuView->value,
            ],
            self::Kitchen => [
                Permission::KdsKitchenView->value,
                Permission::KdsKitchenUpdate->value,
                Permission::MenuView->value,
                Permission::MenuToggleAvailability->value,
            ],
            self::Bar => [
                Permission::KdsBarView->value,
                Permission::KdsBarUpdate->value,
                Permission::MenuView->value,
                Permission::MenuToggleAvailability->value,
            ],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $role): string => $role->value, self::cases());
    }

    /**
     * Role yang dapat dikelola lewat API staff (admin pusat dikelola terpisah).
     *
     * @return array<int, self>
     */
    public static function staffCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $role): bool => $role !== self::Admin,
        ));
    }

    /**
     * @return array<int, string>
     */
    public static function staffValues(): array
    {
        return array_map(fn (self $role): string => $role->value, self::staffCases());
    }
}

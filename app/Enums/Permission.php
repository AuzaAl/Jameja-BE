<?php

namespace App\Enums;

enum Permission: string
{
    // Orders
    case OrdersView = 'orders.view';
    case OrdersCreate = 'orders.create';
    case OrdersEdit = 'orders.edit';
    case OrdersCancel = 'orders.cancel';

    // Sensitive Order Actions
    case OrdersVoid = 'orders.void';
    case OrdersDiscount = 'orders.discount';

    // Tables & Layout
    case TablesView = 'tables.view';
    case TablesManage = 'tables.manage';
    case TablesClose = 'tables.close';

    // Payments
    case PaymentsProcess = 'payments.process';
    case PaymentsRefund = 'payments.refund';

    // Kitchen & Bar (KDS)
    case KdsKitchenView = 'kds.kitchen.view';
    case KdsKitchenUpdate = 'kds.kitchen.update';
    case KdsBarView = 'kds.bar.view';
    case KdsBarUpdate = 'kds.bar.update';

    // Menu Management
    case MenuView = 'menu.view';
    case MenuToggleAvailability = 'menu.availability';
    case MenuManage = 'menu.manage';

    // Management & Reports
    case ReportsView = 'reports.view';
    case OutletsManage = 'outlets.manage';
    case UsersManage = 'users.manage';
    case AuditView = 'audit.view';

    public function label(): string
    {
        return match ($this) {
            self::OrdersView => 'Lihat Pesanan',
            self::OrdersCreate => 'Buat Pesanan',
            self::OrdersEdit => 'Ubah Item Pesanan',
            self::OrdersCancel => 'Batalkan Pesanan',
            self::OrdersVoid => 'Void Item Pesanan',
            self::OrdersDiscount => 'Beri Diskon Pesanan',
            self::TablesView => 'Lihat Status Meja',
            self::TablesManage => 'Kelola Meja & Area',
            self::TablesClose => 'Tutup Meja',
            self::PaymentsProcess => 'Proses Pembayaran Kasir',
            self::PaymentsRefund => 'Refund Pembayaran',
            self::KdsKitchenView => 'Lihat Display Dapur',
            self::KdsKitchenUpdate => 'Update Status Masakan Dapur',
            self::KdsBarView => 'Lihat Display Bar',
            self::KdsBarUpdate => 'Update Status Minuman Bar',
            self::MenuView => 'Lihat Menu',
            self::MenuToggleAvailability => 'Ubah Ketersediaan Stok Menu',
            self::MenuManage => 'Kelola Menu & Harga',
            self::ReportsView => 'Lihat Laporan Penjualan',
            self::OutletsManage => 'Kelola Outlet & Pengaturan',
            self::UsersManage => 'Kelola Staff & Akun',
            self::AuditView => 'Lihat Audit Log Aktivitas',
        };
    }

    /**
     * Menandai apakah aksi ini termasuk aksi sensitif / berisiko tinggi.
     */
    public function isSensitive(): bool
    {
        return match ($this) {
            self::OrdersVoid,
            self::OrdersDiscount,
            self::TablesClose,
            self::PaymentsRefund => true,
            default => false,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $permission): string => $permission->value, self::cases());
    }

    /**
     * @return array<int, string>
     */
    public static function sensitiveValues(): array
    {
        return array_values(array_map(
            fn (self $p): string => $p->value,
            array_filter(self::cases(), fn (self $p): bool => $p->isSensitive())
        ));
    }
}

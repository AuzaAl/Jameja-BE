<?php

namespace App\Models;

use Database\Factories\OperationalSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $outlet_id
 * @property string $tax_percent
 * @property string $service_charge_percent
 * @property int $rounding_increment
 * @property bool $pay_at_end
 * @property string|null $receipt_contact
 * @property string|null $receipt_header
 * @property string|null $receipt_footer
 * @property bool $auto_open_session_on_qr
 * @property bool $require_opening_cash
 * @property bool $blind_cash_count
 * @property int $default_opening_cash
 * @property int $cash_tolerance_amount
 * @property int $auto_lock_minutes
 * @property array<int, array<string, mixed>>|null $printer_routing
 * @property array<int, array<string, mixed>>|null $payment_methods_config
 * @property string|null $mdr_bearer
 * @property array<string, mixed>|null $settlement_account
 * @property array<string, mixed>|null $notification_preferences
 * @property string|null $wifi_info
 *
 * @use HasFactory<OperationalSettingFactory>
 */
#[Fillable([
    'outlet_id',
    'tax_percent',
    'service_charge_percent',
    'rounding_increment',
    'pay_at_end',
    'receipt_contact',
    'receipt_header',
    'receipt_footer',
    'auto_open_session_on_qr',
    'require_opening_cash',
    'blind_cash_count',
    'default_opening_cash',
    'cash_tolerance_amount',
    'auto_lock_minutes',
    'printer_routing',
    'payment_methods_config',
    'mdr_bearer',
    'settlement_account',
    'notification_preferences',
    'wifi_info',
])]
class OperationalSetting extends Model
{
    /** @use HasFactory<OperationalSettingFactory> */
    use HasFactory, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('operational_setting')
            ->logOnly([
                'tax_percent',
                'service_charge_percent',
                'rounding_increment',
                'pay_at_end',
                'receipt_contact',
                'receipt_header',
                'receipt_footer',
                'auto_open_session_on_qr',
                'require_opening_cash',
                'blind_cash_count',
                'default_opening_cash',
                'cash_tolerance_amount',
                'auto_lock_minutes',
                'printer_routing',
                'payment_methods_config',
                'mdr_bearer',
                'settlement_account',
                'notification_preferences',
                'wifi_info',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Ambil pengaturan outlet, atau nilai default bila belum dibuat.
     */
    public static function forOutlet(int $outletId): self
    {
        return static::query()->firstOrNew(
            ['outlet_id' => $outletId],
            [
                'tax_percent' => 0,
                'service_charge_percent' => 0,
                'rounding_increment' => 0,
                'pay_at_end' => true,
                'auto_open_session_on_qr' => false,
                'require_opening_cash' => true,
                'blind_cash_count' => true,
                'default_opening_cash' => 500000,
                'cash_tolerance_amount' => 10000,
                'auto_lock_minutes' => 10,
            ],
        );
    }

    /**
     * Snapshot tarif yang disimpan ke order agar total lama tidak berubah
     * ketika pengaturan operasional diubah di tengah sesi.
     *
     * @return array{tax_percent: string, service_charge_percent: string, rounding_increment: int}
     */
    public function snapshot(): array
    {
        return [
            'tax_percent' => $this->tax_percent,
            'service_charge_percent' => $this->service_charge_percent,
            'rounding_increment' => $this->rounding_increment,
        ];
    }

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return list<array{id: string, name: string, description: string, icon: string, feeBadge: string, enabled: bool}>
     */
    public static function defaultPaymentMethods(): array
    {
        return [
            [
                'id' => 'qris-dinamis',
                'name' => 'QRIS Dinamis (Kasir & Self-Service QR)',
                'description' => 'Otomatis menjadi PAID setelah callback resmi Payment Gateway',
                'icon' => 'qris',
                'feeBadge' => 'MDR 0.7%',
                'enabled' => true,
            ],
            [
                'id' => 'tunai-cash',
                'name' => 'Tunai / Cash (Kasir Counter)',
                'description' => 'Pembayaran tunai langsung di kasir sebelum tutup meja',
                'icon' => 'cash',
                'feeBadge' => '0% Fee',
                'enabled' => true,
            ],
            [
                'id' => 'kartu-debit',
                'name' => 'Kartu Debit (Mesin EDC Bank)',
                'description' => 'Pembayaran kartu debit melalui terminal EDC kasir',
                'icon' => 'debit',
                'feeBadge' => 'MDR 0.15%',
                'enabled' => true,
            ],
            [
                'id' => 'kartu-kredit',
                'name' => 'Kartu Kredit / Credit Card (EDC)',
                'description' => 'Visa / Mastercard melalui terminal EDC kasir',
                'icon' => 'credit',
                'feeBadge' => 'MDR 1.8%',
                'enabled' => true,
            ],
            [
                'id' => 'e-wallet',
                'name' => 'E-Wallet (GoPay, OVO, DANA, ShopeePay)',
                'description' => 'Pembayaran dompet digital terintegrasi kasir POS',
                'icon' => 'ewallet',
                'feeBadge' => 'MDR 1.5%',
                'enabled' => true,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolvedPaymentMethods(): array
    {
        if (is_array($this->payment_methods_config) && $this->payment_methods_config !== []) {
            return $this->payment_methods_config;
        }

        return self::defaultPaymentMethods();
    }

    /**
     * @return list<string>
     */
    public function enabledCustomerMethods(): array
    {
        $enabled = [];

        foreach ($this->resolvedPaymentMethods() as $method) {
            if (! (bool) ($method['enabled'] ?? false)) {
                continue;
            }

            $id = strtolower((string) ($method['id'] ?? ''));
            $icon = strtolower((string) ($method['icon'] ?? ''));

            if ($icon === 'qris' || str_contains($id, 'qris')) {
                $enabled[] = 'qris';
            } elseif ($icon === 'cash' || $icon === 'dollar-sign' || str_contains($id, 'tunai') || str_contains($id, 'cash')) {
                $enabled[] = 'cash';
            } elseif ($icon === 'ewallet' || str_contains($id, 'wallet')) {
                $enabled[] = 'ewallet';
            } elseif (in_array($icon, ['debit', 'credit', 'card', 'credit-card'], true) || str_contains($id, 'kartu') || str_contains($id, 'card')) {
                $enabled[] = 'card';
            }
        }

        return array_values(array_unique($enabled));
    }

    /**
     * @return array{
     *     lowStock: bool,
     *     lowStockThreshold: int,
     *     voidAlert: bool,
     *     dailyDigest: bool,
     *     digestChannel: string,
     *     paidUnclosedMinutes: int,
     *     readyOverdueMinutes: int,
     *     serviceRequestOverdueMinutes: int,
     *     prepOverdueKitchenMinutes: int,
     *     prepOverdueBarMinutes: int,
     *     idleOccupiedMinutes: int,
     *     paymentOverdueMinutes: int
     * }
     */
    public function resolvedNotificationPreferences(): array
    {
        $prefs = is_array($this->notification_preferences) ? $this->notification_preferences : [];

        $digestChannel = (string) ($prefs['digestChannel'] ?? 'in-app');
        if ($digestChannel === 'in-app-email') {
            $digestChannel = 'email';
        }

        return [
            'lowStock' => (bool) ($prefs['lowStock'] ?? true),
            'lowStockThreshold' => max(1, (int) ($prefs['lowStockThreshold'] ?? 5)),
            'voidAlert' => (bool) ($prefs['voidAlert'] ?? true),
            'dailyDigest' => (bool) ($prefs['dailyDigest'] ?? false),
            'digestChannel' => in_array($digestChannel, ['in-app', 'email'], true)
                ? $digestChannel
                : 'in-app',
            'paidUnclosedMinutes' => max(1, (int) ($prefs['paidUnclosedMinutes'] ?? 5)),
            'readyOverdueMinutes' => max(1, (int) ($prefs['readyOverdueMinutes'] ?? 3)),
            'serviceRequestOverdueMinutes' => max(1, (int) ($prefs['serviceRequestOverdueMinutes'] ?? 2)),
            'prepOverdueKitchenMinutes' => max(1, (int) ($prefs['prepOverdueKitchenMinutes'] ?? 15)),
            'prepOverdueBarMinutes' => max(1, (int) ($prefs['prepOverdueBarMinutes'] ?? 8)),
            'idleOccupiedMinutes' => max(1, (int) ($prefs['idleOccupiedMinutes'] ?? 10)),
            'paymentOverdueMinutes' => max(1, (int) ($prefs['paymentOverdueMinutes'] ?? 15)),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_percent' => 'decimal:2',
            'service_charge_percent' => 'decimal:2',
            'rounding_increment' => 'integer',
            'pay_at_end' => 'boolean',
            'auto_open_session_on_qr' => 'boolean',
            'require_opening_cash' => 'boolean',
            'blind_cash_count' => 'boolean',
            'default_opening_cash' => 'integer',
            'cash_tolerance_amount' => 'integer',
            'auto_lock_minutes' => 'integer',
            'printer_routing' => 'array',
            'payment_methods_config' => 'array',
            'settlement_account' => 'array',
            'notification_preferences' => 'array',
        ];
    }
}

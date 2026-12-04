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
        ];
    }
}

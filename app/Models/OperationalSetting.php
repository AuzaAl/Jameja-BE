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
 *
 * @use HasFactory<OperationalSettingFactory>
 */
#[Fillable(['outlet_id', 'tax_percent', 'service_charge_percent', 'rounding_increment', 'pay_at_end'])]
class OperationalSetting extends Model
{
    /** @use HasFactory<OperationalSettingFactory> */
    use HasFactory, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('operational_setting')
            ->logOnly(['tax_percent', 'service_charge_percent', 'rounding_increment', 'pay_at_end'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Ambil pengaturan outlet, atau nilai default nol bila belum dibuat.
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
        ];
    }
}

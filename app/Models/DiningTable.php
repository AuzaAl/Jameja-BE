<?php

namespace App\Models;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use Carbon\Carbon;
use Database\Factories\DiningTableFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int|null $area_id
 * @property int|null $table_group_id
 * @property string $code
 * @property string|null $name
 * @property int $capacity
 * @property int|null $pos_x
 * @property int|null $pos_y
 * @property string|null $qr_token
 * @property int $qr_scans_today
 * @property Carbon|null $qr_scans_date
 * @property DiningTableStatus $status
 * @property Carbon|null $status_changed_at
 * @property bool $is_active
 *
 * @use HasFactory<DiningTableFactory>
 */
#[Fillable(['outlet_id', 'area_id', 'table_group_id', 'code', 'name', 'capacity', 'pos_x', 'pos_y', 'qr_token', 'qr_scans_today', 'qr_scans_date', 'status', 'status_changed_at', 'is_active'])]
class DiningTable extends Model
{
    /** @use HasFactory<DiningTableFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // Only bump status_changed_at when status itself changes so recordQrScan() never resets SLA timers.
        static::saving(function (DiningTable $table): void {
            if (($table->isDirty('status') && ! $table->isDirty('status_changed_at')) || $table->status_changed_at === null) {
                $table->status_changed_at = now();
            }
        });
    }

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * @return BelongsTo<TableGroup, $this>
     */
    public function tableGroup(): BelongsTo
    {
        return $this->belongsTo(TableGroup::class);
    }

    /**
     * Sesi (order) yang sedang aktif di meja ini, jika ada.
     * Satu meja hanya boleh punya satu order aktif sekaligus (enforced di DB).
     *
     * @return HasOne<Order, $this>
     */
    public function activeOrder(): HasOne
    {
        return $this->hasOne(Order::class)->whereIn('status', OrderStatus::activeValues());
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Sesi aktif pada meja ini, termasuk sesi gabungan yang dipimpin meja lain.
     */
    public function activeSession(): ?Order
    {
        $direct = $this->activeOrder()->first();

        if ($direct !== null || $this->table_group_id === null) {
            return $direct;
        }

        return Order::query()
            ->where('table_group_id', $this->table_group_id)
            ->whereIn('status', OrderStatus::activeValues())
            ->first();
    }

    public function isGrouped(): bool
    {
        return $this->table_group_id !== null;
    }

    public function scansTodayCount(): int
    {
        $today = now()->toDateString();

        if ($this->qr_scans_date === null || $this->qr_scans_date->toDateString() !== $today) {
            return 0;
        }

        return (int) $this->qr_scans_today;
    }

    public function recordQrScan(): void
    {
        $today = now()->toDateString();

        if ($this->qr_scans_date === null || $this->qr_scans_date->toDateString() !== $today) {
            $this->forceFill([
                'qr_scans_today' => 1,
                'qr_scans_date' => $today,
            ])->save();

            return;
        }

        $this->increment('qr_scans_today');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'pos_x' => 'integer',
            'pos_y' => 'integer',
            'table_group_id' => 'integer',
            'qr_scans_today' => 'integer',
            'qr_scans_date' => 'date',
            'status' => DiningTableStatus::class,
            'status_changed_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}

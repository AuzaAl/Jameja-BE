<?php

namespace App\Models;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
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
 * @property DiningTableStatus $status
 * @property bool $is_active
 *
 * @use HasFactory<DiningTableFactory>
 */
#[Fillable(['outlet_id', 'area_id', 'table_group_id', 'code', 'name', 'capacity', 'pos_x', 'pos_y', 'qr_token', 'status', 'is_active'])]
class DiningTable extends Model
{
    /** @use HasFactory<DiningTableFactory> */
    use HasFactory;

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
            'status' => DiningTableStatus::class,
            'is_active' => 'boolean',
        ];
    }
}

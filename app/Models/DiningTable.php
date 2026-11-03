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
 * @property string $code
 * @property string|null $name
 * @property int $capacity
 * @property string|null $qr_token
 * @property DiningTableStatus $status
 * @property bool $is_active
 *
 * @use HasFactory<DiningTableFactory>
 */
#[Fillable(['outlet_id', 'area_id', 'code', 'name', 'capacity', 'qr_token', 'status', 'is_active'])]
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'status' => DiningTableStatus::class,
            'is_active' => 'boolean',
        ];
    }
}

<?php

namespace App\Models;

use App\Enums\OrderItemStatus;
use App\Enums\Station;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $order_id
 * @property int|null $menu_id
 * @property string $menu_name
 * @property int $unit_price
 * @property int $quantity
 * @property int $line_total
 * @property Station $station
 * @property OrderItemStatus $status
 * @property string|null $notes
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 *
 * @use HasFactory<OrderItemFactory>
 */
#[Fillable([
    'order_id',
    'menu_id',
    'menu_name',
    'unit_price',
    'quantity',
    'line_total',
    'station',
    'status',
    'notes',
    'voided_at',
    'voided_by',
    'void_reason',
])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Menu, $this>
     */
    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    /**
     * @return HasMany<BillSplitItem, $this>
     */
    public function billSplitItems(): HasMany
    {
        return $this->hasMany(BillSplitItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'quantity' => 'integer',
            'line_total' => 'integer',
            'station' => Station::class,
            'status' => OrderItemStatus::class,
            'voided_at' => 'datetime',
            'voided_by' => 'integer',
        ];
    }
}

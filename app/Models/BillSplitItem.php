<?php

namespace App\Models;

use Database\Factories\BillSplitItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $bill_split_id
 * @property int $order_item_id
 * @property int $quantity
 * @property int $amount
 *
 * @use HasFactory<BillSplitItemFactory>
 */
#[Fillable([
    'bill_split_id',
    'order_item_id',
    'quantity',
    'amount',
])]
class BillSplitItem extends Model
{
    /** @use HasFactory<BillSplitItemFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<BillSplit, $this>
     */
    public function billSplit(): BelongsTo
    {
        return $this->belongsTo(BillSplit::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'amount' => 'integer',
        ];
    }
}

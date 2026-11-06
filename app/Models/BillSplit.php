<?php

namespace App\Models;

use App\Enums\BillSplitType;
use Carbon\Carbon;
use Database\Factories\BillSplitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $order_id
 * @property BillSplitType $type
 * @property string $label
 * @property int $amount
 * @property int $paid_amount
 * @property int $sort_order
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @use HasFactory<BillSplitFactory>
 */
#[Fillable([
    'order_id',
    'type',
    'label',
    'amount',
    'paid_amount',
    'sort_order',
])]
class BillSplit extends Model
{
    /** @use HasFactory<BillSplitFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<BillSplitItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BillSplitItem::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function remainingAmount(): int
    {
        return max(0, (int) $this->amount - (int) $this->paid_amount);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => BillSplitType::class,
            'amount' => 'integer',
            'paid_amount' => 'integer',
            'sort_order' => 'integer',
        ];
    }
}

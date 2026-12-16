<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $voucher_id
 * @property int $order_id
 * @property int $outlet_id
 * @property int $discount_amount
 * @property Carbon $redeemed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'voucher_id',
    'order_id',
    'outlet_id',
    'discount_amount',
    'redeemed_at',
])]
class VoucherRedemption extends Model
{
    /**
     * @return BelongsTo<Voucher, $this>
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
            'voucher_id' => 'integer',
            'order_id' => 'integer',
            'outlet_id' => 'integer',
            'discount_amount' => 'integer',
            'redeemed_at' => 'datetime',
        ];
    }
}

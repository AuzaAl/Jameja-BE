<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $outlet_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $type
 * @property int $value
 * @property int|null $max_discount
 * @property int $min_order_amount
 * @property int|null $usage_limit
 * @property int $used_count
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'outlet_id',
    'code',
    'name',
    'description',
    'type',
    'value',
    'max_discount',
    'min_order_amount',
    'usage_limit',
    'used_count',
    'starts_at',
    'ends_at',
    'is_active',
])]
class Voucher extends Model
{
    public const TYPE_FIXED = 'fixed';

    public const TYPE_PERCENT = 'percent';

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return HasMany<VoucherRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOutlet(Builder $query, int $outletId): Builder
    {
        return $query->where(function (Builder $builder) use ($outletId): void {
            $builder->whereNull('outlet_id')->orWhere('outlet_id', $outletId);
        });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActiveNow(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('is_active', true)
            ->where(function (Builder $builder) use ($now): void {
                $builder->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $builder) use ($now): void {
                $builder->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });
    }

    /**
     * Kembalikan pesan error (Bahasa Indonesia) bila voucher tidak memenuhi syarat,
     * atau null bila valid.
     */
    public function validationErrorFor(int $outletId, int $subtotal): ?string
    {
        if (! $this->is_active) {
            return 'Kode voucher tidak aktif.';
        }

        if ($this->outlet_id !== null && $this->outlet_id !== $outletId) {
            return 'Kode voucher tidak berlaku di outlet ini.';
        }

        $now = now();

        if ($this->starts_at !== null && $this->starts_at->isAfter($now)) {
            return 'Kode voucher belum mulai berlaku.';
        }

        if ($this->ends_at !== null && $this->ends_at->isBefore($now)) {
            return 'Kode voucher sudah melewati masa berlaku.';
        }

        if ($this->usage_limit !== null && $this->used_count >= $this->usage_limit) {
            return 'Kuota pemakaian voucher sudah habis.';
        }

        if ($this->min_order_amount > 0 && $subtotal < $this->min_order_amount) {
            $formatted = number_format($this->min_order_amount, 0, ',', '.');

            return "Minimal pembelian Rp {$formatted} untuk menggunakan voucher ini.";
        }

        return null;
    }

    /**
     * Hitung nominal potongan dalam rupiah (tidak melebihi subtotal).
     */
    public function calculateDiscount(int $subtotal): int
    {
        if ($subtotal <= 0 || $this->value <= 0) {
            return 0;
        }

        if ($this->type === self::TYPE_PERCENT) {
            $percent = min(100, max(0, $this->value));
            $computed = (int) round($subtotal * $percent / 100, 0, PHP_ROUND_HALF_UP);

            if ($this->max_discount !== null && $this->max_discount > 0) {
                $computed = min($computed, $this->max_discount);
            }

            return min($subtotal, $computed);
        }

        return min($subtotal, $this->value);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'value' => 'integer',
            'max_discount' => 'integer',
            'min_order_amount' => 'integer',
            'usage_limit' => 'integer',
            'used_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}

<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use Carbon\Carbon;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $dining_table_id
 * @property int|null $opened_by User (kasir/waiter) yang membuka sesi meja
 * @property string $opened_via Sumber sesi: staff atau qr
 * @property int|null $closed_by User yang menutup sesi meja
 * @property string $code Kode unik pesanan, e.g. ORD-20261103-0001
 * @property OrderStatus $status
 * @property PaymentStatus $payment_status
 * @property int $subtotal Total sebelum diskon (rupiah)
 * @property int $discount_amount Jumlah diskon (rupiah)
 * @property int $total_amount Total akhir (rupiah)
 * @property string|null $notes
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @use HasFactory<OrderFactory>
 */
#[Fillable([
    'outlet_id',
    'dining_table_id',
    'opened_by',
    'opened_via',
    'closed_by',
    'closed_at',
    'code',
    'status',
    'payment_status',
    'subtotal',
    'discount_amount',
    'total_amount',
    'notes',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, LogsActivity;

    /**
     * Catat perubahan status order dan pembayaran untuk audit trail.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'payment_status', 'discount_amount', 'total_amount'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    // ─── Relasi ───────────────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<DiningTable, $this>
     */
    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    /**
     * Staff yang membuka sesi meja ini.
     *
     * @return BelongsTo<User, $this>
     */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * Staff yang menutup sesi meja ini.
     *
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Semua percobaan pembayaran untuk pesanan ini.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Apakah pesanan ini masih dalam sesi aktif (meja masih terisi).
     */
    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * Hitung ulang total_amount dari subtotal dan discount_amount.
     */
    public function recalculate(): void
    {
        $this->total_amount = max(0, $this->subtotal - $this->discount_amount);
    }

    // ─── Casts ────────────────────────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'closed_at' => 'datetime',
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'total_amount' => 'integer',
        ];
    }
}

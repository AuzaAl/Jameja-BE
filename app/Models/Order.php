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
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $dining_table_id
 * @property int|null $table_group_id
 * @property int|null $opened_by User (kasir/waiter) yang membuka sesi meja
 * @property string $opened_via Sumber sesi: staff atau qr
 * @property string $source Sumber order: qr, cashier, atau waiter
 * @property string|null $qr_session_token Token sesi QR aktif untuk mencegah lintas sesi
 * @property int|null $closed_by User yang menutup sesi meja
 * @property string $code Kode unik pesanan, e.g. ORD-20261103-0001
 * @property OrderStatus $status
 * @property Carbon|null $status_changed_at
 * @property PaymentStatus $payment_status
 * @property int $subtotal Total item sebelum diskon (rupiah)
 * @property int $discount_amount Jumlah diskon (rupiah)
 * @property int|null $voucher_id
 * @property string|null $voucher_code
 * @property string $service_charge_percent Snapshot persentase service charge
 * @property int $service_charge_amount Nominal service charge (rupiah)
 * @property string $tax_percent Snapshot persentase pajak
 * @property int $tax_amount Nominal pajak (rupiah)
 * @property int $rounding_increment Snapshot kelipatan pembulatan (rupiah)
 * @property int $rounding_amount Selisih pembulatan (rupiah, bisa negatif)
 * @property int $total_amount Total akhir (rupiah)
 * @property int $paid_amount Nominal yang sudah dibayar (rupiah)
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
    'table_group_id',
    'opened_by',
    'opened_via',
    'source',
    'qr_session_token',
    'closed_by',
    'closed_at',
    'code',
    'status',
    'status_changed_at',
    'payment_status',
    'subtotal',
    'discount_amount',
    'voucher_id',
    'voucher_code',
    'service_charge_percent',
    'service_charge_amount',
    'tax_percent',
    'tax_amount',
    'rounding_increment',
    'rounding_amount',
    'total_amount',
    'paid_amount',
    'notes',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, LogsActivity;

    /**
     * Token sesi QR hanya terekspos secara eksplisit lewat resource sesi aktif.
     *
     * @var list<string>
     */
    protected $hidden = [
        'qr_session_token',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (! is_string($order->qr_session_token) || trim($order->qr_session_token) === '') {
                $order->qr_session_token = Str::uuid()->toString();
            }
        });

        static::saving(function (Order $order): void {
            if (($order->isDirty('status') && ! $order->isDirty('status_changed_at')) || $order->status_changed_at === null) {
                $order->status_changed_at = now();
            }
        });
    }

    /**
     * Catat perubahan status order dan pembayaran untuk audit trail.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'status',
                'payment_status',
                'table_group_id',
                'subtotal',
                'discount_amount',
                'service_charge_amount',
                'tax_amount',
                'rounding_amount',
                'total_amount',
                'paid_amount',
            ])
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
     * @return BelongsTo<TableGroup, $this>
     */
    public function tableGroup(): BelongsTo
    {
        return $this->belongsTo(TableGroup::class);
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
     * @return BelongsTo<Voucher, $this>
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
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

    /**
     * Pembagian tagihan per item atau per orang ([11.6]).
     *
     * @return HasMany<BillSplit, $this>
     */
    public function billSplits(): HasMany
    {
        return $this->hasMany(BillSplit::class)->orderBy('sort_order')->orderBy('id');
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
     * Sisa tagihan yang belum dibayar (rupiah).
     */
    public function remainingAmount(): int
    {
        return max(0, (int) $this->total_amount - (int) $this->paid_amount);
    }

    public function isFullyPaid(): bool
    {
        return $this->remainingAmount() === 0 && (int) $this->total_amount > 0;
    }

    /**
     * Hitung service charge, pajak, pembulatan, dan total akhir dari snapshot
     * tarif operasional yang tersimpan pada order.
     */
    public function recalculate(): void
    {
        $discountedSubtotal = max(0, (int) $this->subtotal - (int) $this->discount_amount);
        $serviceCharge = $this->percentageOf($discountedSubtotal, (float) $this->service_charge_percent);
        $taxableAmount = $discountedSubtotal + $serviceCharge;
        $tax = $this->percentageOf($taxableAmount, (float) $this->tax_percent);
        $beforeRounding = $taxableAmount + $tax;
        $total = $this->roundToIncrement($beforeRounding, (int) $this->rounding_increment);

        $this->service_charge_amount = $serviceCharge;
        $this->tax_amount = $tax;
        $this->rounding_amount = $total - $beforeRounding;
        $this->total_amount = $total;
    }

    private function percentageOf(int $amount, float $percent): int
    {
        if ($amount <= 0 || $percent <= 0) {
            return 0;
        }

        return (int) round($amount * $percent / 100, 0, PHP_ROUND_HALF_UP);
    }

    private function roundToIncrement(int $amount, int $increment): int
    {
        if ($increment <= 0) {
            return max(0, $amount);
        }

        $rounded = intdiv($amount + intdiv($increment, 2), $increment) * $increment;

        return max(0, $rounded);
    }

    // ─── Casts ────────────────────────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'status_changed_at' => 'datetime',
            'payment_status' => PaymentStatus::class,
            'table_group_id' => 'integer',
            'closed_at' => 'datetime',
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'voucher_id' => 'integer',
            'service_charge_percent' => 'decimal:2',
            'service_charge_amount' => 'integer',
            'tax_percent' => 'decimal:2',
            'tax_amount' => 'integer',
            'rounding_increment' => 'integer',
            'rounding_amount' => 'integer',
            'total_amount' => 'integer',
            'paid_amount' => 'integer',
        ];
    }
}

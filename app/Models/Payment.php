<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Carbon\Carbon;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $order_id
 * @property int|null $bill_split_id
 * @property int|null $recorded_by
 * @property string $provider
 * @property string $provider_order_id
 * @property string|null $provider_transaction_id
 * @property string $method
 * @property PaymentStatus $status
 * @property int $amount
 * @property int $refunded_amount
 * @property string $currency
 * @property string|null $reference
 * @property string|null $notes
 * @property string|null $qr_string
 * @property string|null $qr_url
 * @property Carbon|null $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $refunded_at
 * @property Carbon|null $failed_at
 * @property string|null $failure_reason
 * @property string|null $refund_reason
 * @property string|null $provider_refund_id
 * @property array<string, mixed>|null $gateway_response
 * @property array<string, mixed>|null $refund_response
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @use HasFactory<PaymentFactory>
 */
#[Fillable([
    'order_id',
    'bill_split_id',
    'recorded_by',
    'provider',
    'provider_order_id',
    'provider_transaction_id',
    'method',
    'status',
    'amount',
    'refunded_amount',
    'currency',
    'reference',
    'notes',
    'qr_string',
    'qr_url',
    'expires_at',
    'paid_at',
    'refunded_at',
    'failed_at',
    'failure_reason',
    'refund_reason',
    'provider_refund_id',
    'gateway_response',
    'refund_response',
])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /**
     * Respons mentah gateway tidak boleh ikut terserialisasi ke API/log.
     *
     * @var list<string>
     */
    protected $hidden = [
        'gateway_response',
        'refund_response',
    ];

    public function methodLabel(): string
    {
        return match (strtolower($this->method)) {
            'cash' => 'Tunai',
            'qris' => 'QRIS',
            'card' => 'Kartu EDC',
            'ewallet' => 'E-Wallet',
            'transfer' => 'Transfer Bank',
            default => 'Lainnya',
        };
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<BillSplit, $this>
     */
    public function billSplit(): BelongsTo
    {
        return $this->belongsTo(BillSplit::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function effectiveRefundedAmount(): int
    {
        $refunded = (int) $this->refunded_amount;

        return $refunded > 0 ? $refunded : (int) $this->amount;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'bill_split_id' => 'integer',
            'recorded_by' => 'integer',
            'amount' => 'integer',
            'refunded_amount' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'failed_at' => 'datetime',
            'gateway_response' => 'array',
            'refund_response' => 'array',
        ];
    }
}

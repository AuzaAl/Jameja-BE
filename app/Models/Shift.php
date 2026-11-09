<?php

namespace App\Models;

use App\Enums\ShiftStatus;
use Carbon\Carbon;
use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $opened_by
 * @property int|null $closed_by
 * @property ShiftStatus $status
 * @property int $opening_cash
 * @property int|null $expected_cash
 * @property int|null $counted_cash
 * @property int|null $cash_difference
 * @property int $total_sales
 * @property int $cash_sales
 * @property int $non_cash_sales
 * @property int $total_refunds
 * @property int $cash_refunds
 * @property int $total_orders
 * @property array<string, int>|null $cash_breakdown
 * @property string|null $opening_notes
 * @property string|null $closing_notes
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @use HasFactory<ShiftFactory>
 */
#[Fillable([
    'outlet_id',
    'opened_by',
    'closed_by',
    'status',
    'opening_cash',
    'expected_cash',
    'counted_cash',
    'cash_difference',
    'total_sales',
    'cash_sales',
    'non_cash_sales',
    'total_refunds',
    'cash_refunds',
    'total_orders',
    'cash_breakdown',
    'opening_notes',
    'closing_notes',
    'opened_at',
    'closed_at',
])]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use HasFactory, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('shift')
            ->logOnly([
                'status',
                'opening_cash',
                'expected_cash',
                'counted_cash',
                'cash_difference',
                'total_sales',
                'total_refunds',
                'total_orders',
                'closed_by',
                'closed_at',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    public function netSales(): int
    {
        return (int) $this->total_sales - (int) $this->total_refunds;
    }

    public function differenceStatus(): ?string
    {
        if ($this->cash_difference === null) {
            return null;
        }

        return match (true) {
            $this->cash_difference === 0 => 'balanced',
            $this->cash_difference > 0 => 'over',
            default => 'short',
        };
    }

    public function differenceStatusLabel(): ?string
    {
        return match ($this->differenceStatus()) {
            'balanced' => 'Seimbang',
            'over' => 'Lebih',
            'short' => 'Kurang',
            default => null,
        };
    }

    public function durationMinutes(): int
    {
        return (int) $this->opened_at->diffInMinutes($this->closed_at ?? now());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ShiftStatus::class,
            'opening_cash' => 'integer',
            'expected_cash' => 'integer',
            'counted_cash' => 'integer',
            'cash_difference' => 'integer',
            'total_sales' => 'integer',
            'cash_sales' => 'integer',
            'non_cash_sales' => 'integer',
            'total_refunds' => 'integer',
            'cash_refunds' => 'integer',
            'total_orders' => 'integer',
            'cash_breakdown' => 'array',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}

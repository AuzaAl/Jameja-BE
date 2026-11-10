<?php

namespace App\Models;

use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use Carbon\Carbon;
use Database\Factories\ServiceRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $dining_table_id
 * @property int|null $order_id
 * @property ServiceRequestType $type
 * @property ServiceRequestStatus $status
 * @property string|null $notes
 * @property int $request_count
 * @property int|null $handled_by
 * @property Carbon|null $handled_at
 * @property string|null $resolution_notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @use HasFactory<ServiceRequestFactory>
 */
#[Fillable([
    'outlet_id',
    'dining_table_id',
    'order_id',
    'type',
    'status',
    'notes',
    'request_count',
    'handled_by',
    'handled_at',
    'resolution_notes',
])]
class ServiceRequest extends Model
{
    /** @use HasFactory<ServiceRequestFactory> */
    use HasFactory;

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
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function isPending(): bool
    {
        return $this->status->isPending();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ServiceRequestType::class,
            'status' => ServiceRequestStatus::class,
            'request_count' => 'integer',
            'handled_at' => 'datetime',
        ];
    }
}

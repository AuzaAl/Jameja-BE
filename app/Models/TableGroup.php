<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\TableGroupStatus;
use Carbon\Carbon;
use Database\Factories\TableGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $outlet_id
 * @property string|null $name
 * @property TableGroupStatus $status
 * @property Carbon|null $opened_at
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @use HasFactory<TableGroupFactory>
 */
#[Fillable(['outlet_id', 'name', 'status', 'opened_at', 'closed_at'])]
class TableGroup extends Model
{
    /** @use HasFactory<TableGroupFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return HasMany<DiningTable, $this>
     */
    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class)->orderBy('code');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Sesi/tagihan aktif yang sedang memakai grup meja ini.
     *
     * @return HasOne<Order, $this>
     */
    public function activeOrder(): HasOne
    {
        return $this->hasOne(Order::class)->whereIn('status', OrderStatus::activeValues());
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function totalCapacity(): int
    {
        return (int) $this->tables()->sum('capacity');
    }

    public function displayName(): string
    {
        if ($this->name !== null && trim($this->name) !== '') {
            return $this->name;
        }

        $codes = $this->tables->pluck('code')->all();

        return $codes !== [] ? 'Meja '.implode(' + ', $codes) : 'Grup Meja #'.$this->id;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TableGroupStatus::class,
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}

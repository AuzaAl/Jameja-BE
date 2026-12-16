<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property int|null $outlet_id
 * @property string $title
 * @property string|null $subtitle
 * @property string|null $badge_text
 * @property string|null $image_path
 * @property int|null $target_menu_id
 * @property string|null $voucher_code
 * @property int $sort_order
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'outlet_id',
    'title',
    'subtitle',
    'badge_text',
    'image_path',
    'target_menu_id',
    'voucher_code',
    'sort_order',
    'starts_at',
    'ends_at',
    'is_active',
])]
class PromoBanner extends Model
{
    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Menu, $this>
     */
    public function targetMenu(): BelongsTo
    {
        return $this->belongsTo(Menu::class, 'target_menu_id');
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

    public function resolvedImageUrl(): ?string
    {
        if (is_string($this->image_path) && $this->image_path !== '') {
            if (str_starts_with($this->image_path, 'http://') || str_starts_with($this->image_path, 'https://') || str_starts_with($this->image_path, '/')) {
                return $this->image_path;
            }

            return Storage::disk('public')->url($this->image_path);
        }

        if ($this->relationLoaded('targetMenu') && $this->targetMenu !== null && is_string($this->targetMenu->photo_path) && $this->targetMenu->photo_path !== '') {
            return Storage::disk('public')->url($this->targetMenu->photo_path);
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'target_menu_id' => 'integer',
            'sort_order' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}

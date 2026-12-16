<?php

namespace App\Models;

use App\Enums\Station;
use Database\Factories\MenuFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $menu_category_id
 * @property string $name
 * @property string|null $sku
 * @property string|null $description
 * @property string|null $photo_path
 * @property int $price
 * @property int $cost_price
 * @property Station $station
 * @property bool $is_available
 *
 * @use HasFactory<MenuFactory>
 */
#[Fillable(['menu_category_id', 'name', 'sku', 'description', 'photo_path', 'price', 'cost_price', 'station', 'is_available'])]
class Menu extends Model
{
    /** @use HasFactory<MenuFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (Menu $menu): void {
            $station = MenuCategory::query()
                ->whereKey($menu->menu_category_id)
                ->value('station');

            if ($station instanceof Station) {
                $menu->station = $station;
            } elseif (is_string($station)) {
                $menu->station = Station::tryFrom($station) ?? Station::Kitchen;
            }
        });
    }

    /**
     * @return BelongsTo<MenuCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'cost_price' => 'integer',
            'station' => Station::class,
            'is_available' => 'boolean',
        ];
    }
}

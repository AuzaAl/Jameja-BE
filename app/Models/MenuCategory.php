<?php

namespace App\Models;

use App\Enums\Station;
use Database\Factories\MenuCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property Station $station
 * @property string|null $icon
 */
#[Fillable(['name', 'slug', 'sort_order', 'station', 'icon', 'is_active'])]
class MenuCategory extends Model
{
    /** @use HasFactory<MenuCategoryFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updated(function (MenuCategory $category): void {
            if (! $category->wasChanged('station')) {
                return;
            }

            Menu::query()
                ->where('menu_category_id', $category->getKey())
                ->update(['station' => $category->station->value]);
        });
    }

    /**
     * @return HasMany<Menu, $this>
     */
    public function menus(): HasMany
    {
        return $this->hasMany(Menu::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'station' => Station::class,
            'is_active' => 'boolean',
        ];
    }
}

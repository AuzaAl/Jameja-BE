<?php

namespace App\Services\Catalog;

use App\Http\Resources\PromoBannerResource;
use App\Http\Resources\QrMenuResource;
use App\Models\MenuCategory;
use App\Models\PromoBanner;
use Illuminate\Support\Facades\Cache;

class CatalogCacheService
{
    private const VERSION_KEY = 'jameja:catalog:version';

    private const TTL_SECONDS = 300;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function qrCategories(): array
    {
        $key = sprintf('jameja:catalog:v%d:qr_categories', $this->version());

        /** @var array<int, array<string, mixed>> $cached */
        $cached = Cache::remember($key, self::TTL_SECONDS, function (): array {
            $categories = MenuCategory::query()
                ->where('is_active', true)
                ->with(['menus' => fn ($query) => $query->orderBy('name')])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            return $categories->map(fn (MenuCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'station' => $category->station->value,
                'icon' => $category->icon,
                'sort_order' => $category->sort_order,
                'menus' => QrMenuResource::collection($category->menus)->resolve(),
            ])->values()->all();
        });

        return $cached;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activePromoBanners(int $outletId): array
    {
        $key = sprintf('jameja:catalog:v%d:promos:outlet:%d', $this->version(), $outletId);

        /** @var array<int, array<string, mixed>> $cached */
        $cached = Cache::remember($key, self::TTL_SECONDS, function () use ($outletId): array {
            $banners = PromoBanner::query()
                ->forOutlet($outletId)
                ->activeNow()
                ->with('targetMenu')
                ->orderBy('sort_order')
                ->orderByDesc('id')
                ->get();

            return PromoBannerResource::collection($banners)->resolve();
        });

        return $cached;
    }

    public function invalidate(): void
    {
        $next = $this->version() + 1;
        Cache::forever(self::VERSION_KEY, $next);
    }

    private function version(): int
    {
        $raw = Cache::get(self::VERSION_KEY, 1);

        return is_numeric($raw) ? max(1, (int) $raw) : 1;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Enums\Station;
use App\Http\Resources\MenuCategoryResource;
use App\Models\MenuCategory;
use App\Services\Catalog\CatalogCacheService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MenuCategoryController
{
    public function index(Request $request): JsonResponse
    {
        $categories = MenuCategory::query()
            ->withCount('menus')
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            MenuCategoryResource::collection($categories),
            'Daftar kategori menu.',
        );
    }

    public function show(MenuCategory $category): JsonResponse
    {
        $category->load('menus')->loadCount('menus');

        return ApiResponse::success(
            new MenuCategoryResource($category),
            'Detail kategori menu.',
        );
    }

    public function store(Request $request, CatalogCacheService $catalogCache): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'alpha_dash'],
            'station' => ['sometimes', Rule::enum(Station::class)],
            'icon' => ['sometimes', 'nullable', 'string', 'max:40'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['slug'] = $this->uniqueSlug(
            $validated['slug'] ?? $validated['name'],
        );
        $validated['station'] = $validated['station'] ?? Station::Kitchen;
        $validated['is_active'] = $request->boolean('is_active', true);

        $category = MenuCategory::query()->create($validated)->loadCount('menus');
        $catalogCache->invalidate();

        return ApiResponse::created(
            new MenuCategoryResource($category),
            'Kategori menu berhasil dibuat.',
        );
    }

    public function update(Request $request, MenuCategory $category, CatalogCacheService $catalogCache): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash'],
            'station' => ['sometimes', Rule::enum(Station::class)],
            'icon' => ['sometimes', 'nullable', 'string', 'max:40'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($request->has('slug') || $request->has('name')) {
            $validated['slug'] = $this->uniqueSlug(
                $validated['slug'] ?? $validated['name'] ?? $category->name,
                (int) $category->id,
            );
        }

        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }

        $category->update($validated);
        $catalogCache->invalidate();

        return ApiResponse::success(
            new MenuCategoryResource($category->refresh()->loadCount('menus')),
            'Kategori menu berhasil diperbarui.',
        );
    }

    public function destroy(MenuCategory $category, CatalogCacheService $catalogCache): JsonResponse
    {
        if ($category->menus()->exists()) {
            return ApiResponse::conflict(
                'Kategori masih memiliki menu. Pindahkan atau hapus menu terlebih dahulu.',
            );
        }

        $category->delete();
        $catalogCache->invalidate();

        return ApiResponse::noContent('Kategori menu berhasil dihapus.');
    }

    private function uniqueSlug(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'kategori';
        $slug = $base;
        $counter = 2;

        while (
            MenuCategory::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Enums\Station;
use App\Models\MenuCategory;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StationController
{
    public function index(): JsonResponse
    {
        $stations = array_map(
            fn (Station $station): array => $this->stationPayload($station),
            Station::cases(),
        );

        return ApiResponse::success($stations, 'Daftar station tujuan.');
    }

    public function show(string $station): JsonResponse
    {
        $stationEnum = Station::tryFrom($station);

        if ($stationEnum === null) {
            return ApiResponse::notFound('Station tidak ditemukan.');
        }

        return ApiResponse::success(
            $this->stationPayload($stationEnum),
            'Detail station tujuan.',
        );
    }

    public function update(Request $request, string $station): JsonResponse
    {
        $stationEnum = Station::tryFrom($station);

        if ($stationEnum === null) {
            return ApiResponse::notFound('Station tidak ditemukan.');
        }

        $validated = $request->validate([
            'menu_category_ids' => ['required', 'array', 'min:1'],
            'menu_category_ids.*' => ['integer', 'distinct', Rule::exists('menu_categories', 'id')],
        ]);

        /** @var array<int, int> $categoryIds */
        $categoryIds = array_map('intval', $validated['menu_category_ids']);

        DB::transaction(function () use ($stationEnum, $categoryIds): void {
            MenuCategory::query()
                ->whereKey($categoryIds)
                ->get()
                ->each(fn (MenuCategory $category) => $category->update(['station' => $stationEnum]));
        });

        return ApiResponse::success(
            $this->stationPayload($stationEnum),
            'Station tujuan berhasil diperbarui.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function stationPayload(Station $station): array
    {
        $categories = MenuCategory::query()
            ->where('station', $station->value)
            ->withCount('menus')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return [
            'value' => $station->value,
            'label' => $station->label(),
            'categories_count' => $categories->count(),
            'menus_count' => (int) $categories->sum('menus_count'),
            'categories' => $categories->map(fn (MenuCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'menus_count' => (int) $category->menus_count,
            ])->values()->all(),
        ];
    }
}

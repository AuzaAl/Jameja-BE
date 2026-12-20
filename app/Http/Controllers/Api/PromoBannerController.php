<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\PromoBannerResource;
use App\Models\PromoBanner;
use App\Services\Catalog\CatalogCacheService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PromoBannerController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        $banners = PromoBanner::query()
            ->with('targetMenu')
            ->when(
                $outletId !== null && ! $request->boolean('all_outlets'),
                fn ($query) => $query->forOutlet($outletId),
            )
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(
            PromoBannerResource::collection($banners),
            'Daftar banner promo.',
        );
    }

    public function store(
        Request $request,
        OutletContext $outletContext,
        CatalogCacheService $catalogCache,
    ): JsonResponse {
        $validated = $request->validate([
            'outlet_id' => ['sometimes', 'nullable', 'integer', 'exists:outlets,id'],
            'all_outlets' => ['sometimes', 'boolean'],
            'title' => ['required', 'string', 'max:140'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'badge_text' => ['sometimes', 'nullable', 'string', 'max:60'],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'target_menu_id' => ['sometimes', 'nullable', 'integer', 'exists:menus,id'],
            'voucher_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $outletId = $request->boolean('all_outlets')
            ? null
            : ($validated['outlet_id'] ?? $outletContext->id($request));

        $banner = PromoBanner::query()->create([
            'outlet_id' => $outletId,
            'title' => $validated['title'],
            'subtitle' => $validated['subtitle'] ?? null,
            'badge_text' => $validated['badge_text'] ?? null,
            'image_path' => $validated['image_path'] ?? null,
            'target_menu_id' => $validated['target_menu_id'] ?? null,
            'voucher_code' => isset($validated['voucher_code']) && trim((string) $validated['voucher_code']) !== ''
                ? strtoupper(trim((string) $validated['voucher_code']))
                : null,
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'is_active' => $request->boolean('is_active', true),
        ])->load('targetMenu');

        $catalogCache->invalidate();

        return ApiResponse::created(
            new PromoBannerResource($banner),
            'Banner promo berhasil dibuat.',
        );
    }

    public function update(
        Request $request,
        PromoBanner $promoBanner,
        CatalogCacheService $catalogCache,
    ): JsonResponse {
        $validated = $request->validate([
            'outlet_id' => ['sometimes', 'nullable', 'integer', 'exists:outlets,id'],
            'title' => ['sometimes', 'required', 'string', 'max:140'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'badge_text' => ['sometimes', 'nullable', 'string', 'max:60'],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'target_menu_id' => ['sometimes', 'nullable', 'integer', 'exists:menus,id'],
            'voucher_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('voucher_code', $validated)) {
            $trimmed = trim((string) ($validated['voucher_code'] ?? ''));
            $validated['voucher_code'] = $trimmed !== '' ? strtoupper($trimmed) : null;
        }

        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }

        $oldPath = $promoBanner->image_path;
        $promoBanner->update($validated);

        if (array_key_exists('image_path', $validated) && $oldPath !== $validated['image_path']) {
            $this->deleteLocalImage($oldPath);
        }

        $catalogCache->invalidate();

        return ApiResponse::success(
            new PromoBannerResource($promoBanner->refresh()->load('targetMenu')),
            'Banner promo berhasil diperbarui.',
        );
    }

    public function uploadImage(
        Request $request,
        PromoBanner $promoBanner,
        CatalogCacheService $catalogCache,
    ): JsonResponse {
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $file = $request->file('image');

        if ($file === null) {
            return ApiResponse::validationError(['image' => ['Gambar promo wajib diunggah.']]);
        }

        $oldPath = $promoBanner->image_path;
        $path = $file->store('promos', 'public');

        if (! is_string($path)) {
            return ApiResponse::error('Gagal menyimpan gambar promo.', 500);
        }

        $promoBanner->update(['image_path' => $path]);
        $this->deleteLocalImage($oldPath);
        $catalogCache->invalidate();

        return ApiResponse::success(
            new PromoBannerResource($promoBanner->refresh()->load('targetMenu')),
            'Gambar banner promo berhasil diunggah.',
        );
    }

    public function destroy(PromoBanner $promoBanner, CatalogCacheService $catalogCache): JsonResponse
    {
        $oldPath = $promoBanner->image_path;
        $promoBanner->delete();
        $this->deleteLocalImage($oldPath);
        $catalogCache->invalidate();

        return ApiResponse::noContent('Banner promo berhasil dihapus.');
    }

    private function deleteLocalImage(?string $path): void
    {
        if (
            is_string($path)
            && $path !== ''
            && ! str_starts_with($path, '/')
            && ! str_starts_with($path, 'http')
        ) {
            Storage::disk('public')->delete($path);
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\AreaResource;
use App\Models\Area;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AreaController
{
    public function index(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $areas = Area::query()
            ->where('outlet_id', $outletId)
            ->withCount('diningTables')
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            AreaResource::collection($areas),
            'Daftar area meja.',
        );
    }

    public function show(Request $request, Area $area, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $area->outlet_id !== $outletId) {
            return ApiResponse::notFound('Area tidak ditemukan pada outlet aktif.');
        }

        $area->load('diningTables')->loadCount('diningTables');

        return ApiResponse::success(
            new AreaResource($area),
            'Detail area meja.',
        );
    }

    public function store(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('areas')->where(fn ($query) => $query->where('outlet_id', $outletId)),
            ],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['outlet_id'] = $outletId;
        $validated['is_active'] = $request->boolean('is_active', true);

        $area = Area::query()->create($validated)->loadCount('diningTables');

        return ApiResponse::created(
            new AreaResource($area),
            'Area meja berhasil dibuat.',
        );
    }

    public function update(Request $request, Area $area, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $area->outlet_id !== $outletId) {
            return ApiResponse::notFound('Area tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('areas')
                    ->where(fn ($query) => $query->where('outlet_id', $outletId))
                    ->ignore($area->id),
            ],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($request->has('is_active')) {
            $validated['is_active'] = $request->boolean('is_active');
        }

        $area->update($validated);

        return ApiResponse::success(
            new AreaResource($area->refresh()->loadCount('diningTables')),
            'Area meja berhasil diperbarui.',
        );
    }

    public function destroy(Request $request, Area $area, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $area->outlet_id !== $outletId) {
            return ApiResponse::notFound('Area tidak ditemukan pada outlet aktif.');
        }

        if ($area->diningTables()->exists()) {
            return ApiResponse::conflict(
                'Area masih memiliki meja. Pindahkan atau hapus meja terlebih dahulu.',
            );
        }

        $area->delete();

        return ApiResponse::noContent('Area meja berhasil dihapus.');
    }
}

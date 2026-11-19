<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QrMenuResource;
use App\Http\Resources\QrTableResource;
use App\Models\MenuCategory;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class QrMenuController
{
    public function index(string $token, QrContext $context): JsonResponse
    {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $categories = MenuCategory::query()
            ->where('is_active', true)
            ->with(['menus' => fn ($query) => $query->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return ApiResponse::success([
            'table' => new QrTableResource($table),
            'categories' => $categories->map(fn (MenuCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'sort_order' => $category->sort_order,
                'menus' => QrMenuResource::collection($category->menus),
            ])->values(),
        ], 'Menu untuk meja ini.');
    }
}

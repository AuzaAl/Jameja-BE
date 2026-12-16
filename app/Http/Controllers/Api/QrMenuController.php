<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QrTableResource;
use App\Models\OperationalSetting;
use App\Services\Catalog\CatalogCacheService;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class QrMenuController
{
    public function index(
        string $token,
        QrContext $context,
        CatalogCacheService $catalogCache,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $setting = OperationalSetting::forOutlet((int) $table->outlet_id);

        return ApiResponse::success([
            'table' => new QrTableResource($table),
            'outlet' => $table->outlet !== null ? [
                'id' => $table->outlet->id,
                'name' => $table->outlet->name,
                'slug' => $table->outlet->slug,
                'address' => $table->outlet->address,
                'phone' => $table->outlet->phone,
                'operating_hours' => $table->outlet->operating_hours,
            ] : null,
            'settings' => [
                'tax_percent' => (float) $setting->tax_percent,
                'service_charge_percent' => (float) $setting->service_charge_percent,
                'rounding_increment' => (int) $setting->rounding_increment,
                'pay_at_end' => (bool) $setting->pay_at_end,
                'enabled_payment_methods' => $setting->enabledCustomerMethods(),
                'wifi_info' => $setting->wifi_info,
            ],
            'promos' => $catalogCache->activePromoBanners((int) $table->outlet_id),
            'categories' => $catalogCache->qrCategories(),
        ], 'Menu untuk meja ini.');
    }
}

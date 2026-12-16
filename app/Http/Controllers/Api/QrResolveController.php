<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QrTableResource;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrResolveController
{
    /**
     * Resolve URL standar `/m/{outletSlug}/{tableCode}` (dengan atau tanpa ?token=).
     * Mengembalikan metadata meja/outlet serta qr_token agar FE dapat memanggil
     * endpoint `/api/qr/{token}/*` sembari menjaga URL browser tetap bersih.
     */
    public function resolve(string $outletSlug, string $tableCode, Request $request): JsonResponse
    {
        /** @var Outlet|null $outlet */
        $outlet = Outlet::query()
            ->where('slug', $outletSlug)
            ->where('is_active', true)
            ->first();

        if ($outlet === null) {
            return ApiResponse::notFound('Outlet tidak ditemukan.');
        }

        /** @var DiningTable|null $table */
        $table = DiningTable::query()
            ->where('outlet_id', $outlet->id)
            ->whereRaw('LOWER(code) = ?', [strtolower($tableCode)])
            ->with(['area', 'tableGroup', 'outlet'])
            ->first();

        if ($table === null) {
            return ApiResponse::notFound('Meja tidak ditemukan di outlet ini.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $providedToken = trim((string) ($request->query('token') ?? $request->query('t') ?? ''));

        if ($providedToken !== '' && is_string($table->qr_token) && $table->qr_token !== '' && ! hash_equals($table->qr_token, $providedToken)) {
            return ApiResponse::error(
                'Kode QR meja sudah diperbarui. Silakan pindai ulang QR terbaru di meja.',
                409,
                null,
                null,
                'qr_token_rotated',
            );
        }

        if ($request->boolean('scan', true)) {
            $table->recordQrScan();
        }

        $setting = OperationalSetting::forOutlet((int) $outlet->id);

        return ApiResponse::success([
            'token' => $table->qr_token,
            'outlet' => [
                'id' => $outlet->id,
                'name' => $outlet->name,
                'slug' => $outlet->slug,
                'address' => $outlet->address,
                'phone' => $outlet->phone,
                'operating_hours' => $outlet->operating_hours,
            ],
            'table' => new QrTableResource($table),
            'settings' => [
                'tax_percent' => (float) $setting->tax_percent,
                'service_charge_percent' => (float) $setting->service_charge_percent,
                'rounding_increment' => (int) $setting->rounding_increment,
                'pay_at_end' => (bool) $setting->pay_at_end,
                'enabled_payment_methods' => $setting->enabledCustomerMethods(),
                'wifi_info' => $setting->wifi_info,
            ],
        ], 'Meja berhasil ditemukan.');
    }

    /**
     * Resolve legacy `/qr/{token}` ke canonical `(outlet_slug, table_code)` untuk redirect bersih.
     */
    public function resolveToken(string $token): JsonResponse
    {
        /** @var DiningTable|null $table */
        $table = DiningTable::query()
            ->where('qr_token', $token)
            ->with('outlet')
            ->first();

        if ($table === null || $table->outlet === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        return ApiResponse::success([
            'outlet_slug' => $table->outlet->slug,
            'table_code' => $table->code,
            'token' => $table->qr_token,
        ], 'QR meja ditemukan.');
    }
}

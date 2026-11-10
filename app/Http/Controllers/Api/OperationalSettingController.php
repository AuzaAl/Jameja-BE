<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OperationalSettingResource;
use App\Models\OperationalSetting;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationalSettingController
{
    public function show(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $setting = OperationalSetting::forOutlet($outletId);

        return ApiResponse::success(
            new OperationalSettingResource($setting),
            'Pengaturan operasional outlet.',
        );
    }

    public function update(Request $request, OutletContext $outletContext): JsonResponse
    {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        $validated = $request->validate([
            'tax_percent' => ['required', 'numeric', 'between:0,100'],
            'service_charge_percent' => ['required', 'numeric', 'between:0,100'],
            'rounding_increment' => ['required', 'integer', 'min:0', 'max:10000'],
            'pay_at_end' => ['sometimes', 'boolean'],
        ]);

        $current = OperationalSetting::forOutlet($outletId);

        /** @var OperationalSetting $setting */
        $setting = OperationalSetting::query()->updateOrCreate(
            ['outlet_id' => $outletId],
            [
                'tax_percent' => $validated['tax_percent'],
                'service_charge_percent' => $validated['service_charge_percent'],
                'rounding_increment' => $validated['rounding_increment'],
                'pay_at_end' => array_key_exists('pay_at_end', $validated)
                    ? (bool) $validated['pay_at_end']
                    : (bool) $current->pay_at_end,
            ],
        );

        return ApiResponse::success(
            new OperationalSettingResource($setting),
            'Pengaturan operasional berhasil diperbarui.',
        );
    }
}

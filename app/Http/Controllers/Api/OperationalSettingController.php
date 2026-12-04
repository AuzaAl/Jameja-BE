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
            'tax_percent' => ['sometimes', 'numeric', 'between:0,100'],
            'service_charge_percent' => ['sometimes', 'numeric', 'between:0,100'],
            'rounding_increment' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'pay_at_end' => ['sometimes', 'boolean'],
            'receipt_contact' => ['sometimes', 'nullable', 'string', 'max:160'],
            'receipt_header' => ['sometimes', 'nullable', 'string', 'max:255'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'auto_open_session_on_qr' => ['sometimes', 'boolean'],
            'require_opening_cash' => ['sometimes', 'boolean'],
            'blind_cash_count' => ['sometimes', 'boolean'],
            'default_opening_cash' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'cash_tolerance_amount' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'auto_lock_minutes' => ['sometimes', 'integer', 'min:1', 'max:240'],
            'printer_routing' => ['sometimes', 'nullable', 'array', 'max:10'],
            'printer_routing.*.id' => ['required_with:printer_routing', 'string', 'max:60'],
            'printer_routing.*.name' => ['required_with:printer_routing', 'string', 'max:120'],
            'printer_routing.*.deviceModel' => ['required_with:printer_routing', 'string', 'max:160'],
            'printer_routing.*.status' => ['required_with:printer_routing', 'in:Online,Offline'],
        ]);

        $current = OperationalSetting::forOutlet($outletId);

        /** @var OperationalSetting $setting */
        $setting = OperationalSetting::query()->updateOrCreate(
            ['outlet_id' => $outletId],
            [
                'tax_percent' => $validated['tax_percent'] ?? $current->tax_percent ?? 0,
                'service_charge_percent' => $validated['service_charge_percent'] ?? $current->service_charge_percent ?? 0,
                'rounding_increment' => $validated['rounding_increment'] ?? $current->rounding_increment ?? 0,
                'pay_at_end' => array_key_exists('pay_at_end', $validated)
                    ? (bool) $validated['pay_at_end']
                    : (bool) ($current->pay_at_end ?? true),
                'receipt_contact' => array_key_exists('receipt_contact', $validated)
                    ? $validated['receipt_contact']
                    : $current->receipt_contact,
                'receipt_header' => array_key_exists('receipt_header', $validated)
                    ? $validated['receipt_header']
                    : $current->receipt_header,
                'receipt_footer' => array_key_exists('receipt_footer', $validated)
                    ? $validated['receipt_footer']
                    : $current->receipt_footer,
                'auto_open_session_on_qr' => array_key_exists('auto_open_session_on_qr', $validated)
                    ? (bool) $validated['auto_open_session_on_qr']
                    : (bool) ($current->auto_open_session_on_qr ?? false),
                'require_opening_cash' => array_key_exists('require_opening_cash', $validated)
                    ? (bool) $validated['require_opening_cash']
                    : (bool) ($current->require_opening_cash ?? true),
                'blind_cash_count' => array_key_exists('blind_cash_count', $validated)
                    ? (bool) $validated['blind_cash_count']
                    : (bool) ($current->blind_cash_count ?? true),
                'default_opening_cash' => $validated['default_opening_cash'] ?? $current->default_opening_cash ?? 500000,
                'cash_tolerance_amount' => $validated['cash_tolerance_amount'] ?? $current->cash_tolerance_amount ?? 10000,
                'auto_lock_minutes' => $validated['auto_lock_minutes'] ?? $current->auto_lock_minutes ?? 10,
                'printer_routing' => array_key_exists('printer_routing', $validated)
                    ? $validated['printer_routing']
                    : $current->printer_routing,
            ],
        );

        return ApiResponse::success(
            new OperationalSettingResource($setting),
            'Pengaturan operasional berhasil diperbarui.',
        );
    }
}

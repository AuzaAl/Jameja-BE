<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QrOrderResource;
use App\Http\Resources\VoucherResource;
use App\Services\Promos\VoucherService;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrVoucherController
{
    public function validateCode(
        string $token,
        Request $request,
        QrContext $context,
        VoucherService $voucherService,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'subtotal' => ['required', 'integer', 'min:0'],
        ]);

        $result = $voucherService->validateCode(
            (string) $validated['code'],
            (int) $table->outlet_id,
            (int) $validated['subtotal'],
        );

        return ApiResponse::success([
            'voucher' => new VoucherResource($result['voucher']),
            'discount_amount' => $result['discount_amount'],
        ], 'Kode voucher valid.');
    }

    public function applyToSession(
        string $token,
        Request $request,
        QrContext $context,
        VoucherService $voucherService,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        $activeSession = $context->activeOrder($table);

        if ($activeSession === null) {
            return ApiResponse::conflict('Belum ada pesanan aktif pada meja ini.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $activeSession, requireWhenActive: true)) {
            return $mismatch;
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        $updated = $voucherService->applyToOrder($activeSession, (string) $validated['code']);
        $updated->load(['items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id')]);

        return ApiResponse::success([
            'order' => new QrOrderResource($updated),
        ], sprintf('Voucher %s berhasil diterapkan.', $updated->voucher_code));
    }

    public function removeFromSession(
        string $token,
        Request $request,
        QrContext $context,
        VoucherService $voucherService,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        $activeSession = $context->activeOrder($table);

        if ($activeSession === null) {
            return ApiResponse::conflict('Belum ada pesanan aktif pada meja ini.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $activeSession, requireWhenActive: true)) {
            return $mismatch;
        }

        $updated = $voucherService->removeFromOrder($activeSession);
        $updated->load(['items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id')]);

        return ApiResponse::success([
            'order' => new QrOrderResource($updated),
        ], 'Voucher berhasil dilepas.');
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QrOrderResource;
use App\Models\OperationalSetting;
use App\Services\Orders\OrderService;
use App\Services\Promos\VoucherService;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrOrderController
{
    public function store(
        string $token,
        Request $request,
        OrderService $orders,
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

        $activeSession = $context->activeOrder($table);

        if ($mismatch = $context->resolveSessionHeader($request, $activeSession)) {
            return $mismatch;
        }

        if ($activeSession !== null) {
            return ApiResponse::error(
                'Sesi meja sudah aktif. Silakan tambahkan item ke pesanan yang ada.',
                409,
                null,
                ['order_id' => $activeSession->id, 'order_code' => $activeSession->code],
                'active_session_exists',
            );
        }

        $setting = OperationalSetting::forOutlet((int) $table->outlet_id);
        $autoOpenEnabled = (bool) $setting->auto_open_session_on_qr
            || (bool) config('tables.auto_open_session_on_qr', false);

        if (! $autoOpenEnabled) {
            return ApiResponse::error(
                'Pembuatan sesi otomatis lewat QR sedang dinonaktifkan.',
                409,
                null,
                ['auto_session_enabled' => false],
                'auto_session_disabled',
            );
        }

        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'voucher_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.menu_id' => ['required', 'integer', 'exists:menus,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $order = $orders->create(
            table: $table,
            openedBy: null,
            openedVia: 'qr',
            items: $validated['items'],
            notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
        );

        $voucherCode = trim((string) ($validated['voucher_code'] ?? ''));
        if ($voucherCode !== '') {
            $order = $voucherService->applyToOrder($order, $voucherCode);
            $order->load(['items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id')]);
        }

        return ApiResponse::created([
            'order' => new QrOrderResource($order),
        ], sprintf('Pesanan %s berhasil dibuat lewat QR.', $order->code));
    }

    public function addItems(
        string $token,
        Request $request,
        OrderService $orders,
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

        $activeSession = $context->activeOrder($table);

        if ($activeSession === null) {
            return ApiResponse::conflict('Tidak ada sesi aktif pada meja ini.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $activeSession, requireWhenActive: true)) {
            return $mismatch;
        }

        $validated = $request->validate([
            'voucher_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.menu_id' => ['required', 'integer', 'exists:menus,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $updatedOrder = $orders->addItems($activeSession, $validated['items']);

        $voucherCode = trim((string) ($validated['voucher_code'] ?? ''));
        if ($voucherCode !== '') {
            $updatedOrder = $voucherService->applyToOrder($updatedOrder, $voucherCode);
            $updatedOrder->load(['items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id')]);
        }

        return ApiResponse::success([
            'order' => new QrOrderResource($updatedOrder),
        ], 'Item pesanan berhasil ditambahkan.');
    }
}

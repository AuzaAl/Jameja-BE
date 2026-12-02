<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QrOrderResource;
use App\Http\Resources\QrPaymentResource;
use App\Models\Payment;
use App\Services\Payments\PaymentService;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrPaymentController
{
    public function store(
        string $token,
        Request $request,
        QrContext $context,
        PaymentService $payments,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $order = $context->activeOrder($table);

        if ($order === null) {
            return ApiResponse::conflict('Tidak ada sesi aktif pada meja ini.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $order, requireWhenActive: true)) {
            return $mismatch;
        }

        $payment = $payments->createQris($order);
        $order->refresh()->load([
            'items' => fn ($query) => $query->whereNull('voided_at')->orderBy('id'),
        ]);

        return ApiResponse::created([
            'order' => new QrOrderResource($order),
            'payment' => new QrPaymentResource($payment),
        ], sprintf('Pembayaran QRIS untuk pesanan %s berhasil dibuat.', $order->code));
    }

    public function show(
        string $token,
        int $payment,
        Request $request,
        QrContext $context,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        if (! $table->is_active) {
            return ApiResponse::conflict('Meja sedang tidak aktif.');
        }

        $order = $context->activeOrder($table);

        if ($order === null) {
            return ApiResponse::notFound('Tidak ada sesi aktif pada meja ini.');
        }

        if ($mismatch = $context->resolveSessionHeader($request, $order)) {
            return $mismatch;
        }

        /** @var Payment|null $paymentModel */
        $paymentModel = $order->payments()->whereKey($payment)->first();

        if ($paymentModel === null) {
            return ApiResponse::notFound('Pembayaran tidak ditemukan pada sesi ini.');
        }

        return ApiResponse::success([
            'order_id' => $order->id,
            'order_code' => $order->code,
            'payment_status' => $order->payment_status->value,
            'payment_status_label' => $order->payment_status->label(),
            'total_amount' => (int) $order->total_amount,
            'paid_amount' => (int) $order->paid_amount,
            'remaining_amount' => $order->remainingAmount(),
            'payment' => new QrPaymentResource($paymentModel),
        ], 'Status pembayaran QRIS.');
    }
}

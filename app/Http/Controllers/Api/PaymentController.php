<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OrderResource;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController
{
    public function index(
        Request $request,
        Order $order,
        OutletContext $outletContext,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        $payments = $order->payments()->latest('id')->limit(20)->get();
        $latest = $payments->first();

        return ApiResponse::success([
            'order_id' => $order->id,
            'order_code' => $order->code,
            'payment_status' => $order->payment_status->value,
            'payment_status_label' => $order->payment_status->label(),
            'total_amount' => (int) $order->total_amount,
            'paid_amount' => (int) $order->paid_amount,
            'remaining_amount' => $order->remainingAmount(),
            'latest_payment' => $latest !== null ? new PaymentResource($latest) : null,
            'payments' => PaymentResource::collection($payments),
        ], 'Status pembayaran pesanan.');
    }

    public function createQris(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        PaymentService $payments,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        $validated = $request->validate([
            'bill_split_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $billSplitId = isset($validated['bill_split_id'])
            ? (int) $validated['bill_split_id']
            : null;

        $payment = $payments->createQris($order, $billSplitId);

        return ApiResponse::created([
            'order' => new OrderResource($order->fresh()),
            'payment' => new PaymentResource($payment),
        ], sprintf('Pembayaran QRIS untuk pesanan %s berhasil dibuat.', $order->code));
    }

    public function recordManual(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        PaymentService $payments,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'string', 'in:cash,card,transfer,ewallet,other'],
            'bill_split_id' => ['nullable', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $payment = $payments->recordManualPayment(
            $order,
            $user,
            (int) $validated['amount'],
            (string) $validated['method'],
            isset($validated['bill_split_id']) ? (int) $validated['bill_split_id'] : null,
            isset($validated['reference']) ? (string) $validated['reference'] : null,
            isset($validated['notes']) ? (string) $validated['notes'] : null,
        );

        return ApiResponse::created([
            'order' => new OrderResource($order->fresh()),
            'payment' => new PaymentResource($payment),
        ], sprintf('Pembayaran manual untuk pesanan %s berhasil dicatat.', $order->code));
    }

    public function refund(
        Request $request,
        Order $order,
        OutletContext $outletContext,
        PaymentService $payments,
    ): JsonResponse {
        $outletId = $outletContext->id($request);

        if ($outletId === null) {
            return ApiResponse::conflict('Pilih outlet terlebih dahulu untuk melanjutkan.');
        }

        if ((int) $order->outlet_id !== $outletId) {
            return ApiResponse::notFound('Pesanan tidak ditemukan pada outlet aktif.');
        }

        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $result = $payments->refund($order, $user, (string) $validated['reason']);

        return ApiResponse::success([
            'order' => new OrderResource($order->fresh()),
            'payment' => new PaymentResource($result['payment']),
            'audit_log_id' => $result['activity_id'],
        ], sprintf('Refund penuh untuk pesanan %s berhasil diproses.', $order->code));
    }
}

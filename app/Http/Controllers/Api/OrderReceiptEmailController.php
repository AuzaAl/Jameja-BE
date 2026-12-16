<?php

namespace App\Http\Controllers\Api;

use App\Mail\OrderReceiptMail;
use App\Models\Order;
use App\Services\Qr\QrContext;
use App\Support\ApiResponse;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class OrderReceiptEmailController
{
    public function sendForStaff(
        Request $request,
        Order $order,
        OutletContext $outletContext,
    ): JsonResponse {
        if ($order->outlet_id !== $outletContext->id($request)) {
            return ApiResponse::notFound('Pesanan tidak ditemukan di outlet ini.');
        }

        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:160'],
        ]);

        Mail::to((string) $validated['email'])->queue(new OrderReceiptMail($order));

        return ApiResponse::success([
            'order_code' => $order->code,
            'email' => (string) $validated['email'],
        ], 'Struk digital sedang dikirim ke email tujuan.');
    }

    public function sendForQr(
        string $token,
        Request $request,
        QrContext $context,
    ): JsonResponse {
        $table = $context->findTable($token);

        if ($table === null) {
            return ApiResponse::notFound('QR meja tidak ditemukan.');
        }

        $order = $context->activeOrder($table)
            ?? $table->orders()->latest('id')->first();

        if ($order === null) {
            return ApiResponse::conflict('Belum ada pesanan untuk meja ini.');
        }

        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:160'],
        ]);

        Mail::to((string) $validated['email'])->queue(new OrderReceiptMail($order));

        return ApiResponse::success([
            'order_code' => $order->code,
            'email' => (string) $validated['email'],
        ], 'Struk digital sedang dikirim ke email Anda.');
    }
}

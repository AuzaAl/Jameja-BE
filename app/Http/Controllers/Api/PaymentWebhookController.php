<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Payments\PaymentGateway;
use App\Services\Payments\PaymentService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController
{
    public function __invoke(
        Request $request,
        PaymentGateway $gateway,
        PaymentService $payments,
    ): JsonResponse {
        $notification = $gateway->parseNotification($request);
        $result = $payments->handleNotification($notification);

        if ($result === null) {
            Log::warning('Payment webhook received for an unknown provider order.', [
                'provider' => $gateway->name(),
                'provider_order_id' => $notification->providerOrderId,
                'status' => $notification->status->value,
            ]);

            return ApiResponse::success(null, 'Notifikasi pembayaran diabaikan.');
        }

        return ApiResponse::success([
            'payment_id' => $result->payment->getKey(),
            'status' => $result->payment->status->value,
            'duplicate' => $result->duplicate,
            'changed' => $result->changed,
        ], $result->duplicate
            ? 'Notifikasi pembayaran sudah pernah diproses.'
            : 'Notifikasi pembayaran berhasil diproses.');
    }
}

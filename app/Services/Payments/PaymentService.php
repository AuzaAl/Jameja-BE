<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Events\CashierPaymentReceived;
use App\Events\PaymentStatusChanged;
use App\Exceptions\Payments\InvalidPaymentNotificationException;
use App\Exceptions\Payments\PaymentGatewayException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Audit\SensitiveActionLogger;
use App\Services\Payments\Data\PaymentNotification;
use App\Services\Payments\Data\PaymentWebhookResult;
use App\Services\Payments\Data\QrisChargeResult;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Orkestrasi pembayaran QRIS dan notifikasi gateway ([10.2]-[10.5]).
 *
 * Order dan payment selalu dikunci dengan urutan order -> payment agar webhook
 * dan pembuatan QRIS tidak saling menimpa.
 */
final class PaymentService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly SensitiveActionLogger $activityLogger,
    ) {}

    public function createQris(Order $order): Payment
    {
        $provider = $this->gateway->name();

        /** @var array{payment: Payment, reuse: bool, expired: bool} $prepared */
        $prepared = DB::transaction(function () use ($order, $provider): array {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_status->isSettled()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan ini sudah dibayar.');
            }

            if (! $lockedOrder->status->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan sudah tidak aktif dan tidak dapat dibayar.');
            }

            if ($lockedOrder->total_amount <= 0) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Total tagihan harus lebih dari 0.');
            }

            /** @var Payment|null $existing */
            $existing = $lockedOrder->payments()
                ->where('provider', $provider)
                ->where('status', PaymentStatus::Pending->value)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->expires_at === null || $existing->expires_at->isFuture()) {
                    if ($existing->qr_url === null && $existing->qr_string === null) {
                        abort(Response::HTTP_CONFLICT, 'Pembayaran QRIS sedang dibuat. Silakan coba lagi.');
                    }

                    return ['payment' => $existing, 'reuse' => true, 'expired' => false];
                }

                return ['payment' => $existing, 'reuse' => false, 'expired' => true];
            }

            $sequence = $lockedOrder->payments()->count() + 1;

            /** @var Payment $payment */
            $payment = $lockedOrder->payments()->create([
                'provider' => $provider,
                'provider_order_id' => sprintf('%s-%02d', $lockedOrder->code, $sequence),
                'method' => 'qris',
                'status' => PaymentStatus::Pending,
                'amount' => $lockedOrder->total_amount,
                'currency' => 'IDR',
                'expires_at' => now()->addMinutes(max(1, (int) config(
                    'payment.gateways.'.$provider.'.qris_expiry_minutes',
                    15,
                ))),
            ]);

            $this->applyStatus($lockedOrder, PaymentStatus::Pending, $payment);

            return ['payment' => $payment, 'reuse' => false, 'expired' => false];
        });

        /** @var Payment $payment */
        $payment = $prepared['payment'];

        if ($prepared['reuse']) {
            return $payment;
        }

        if ($prepared['expired']) {
            return $this->replaceExpiredPayment($order, $payment);
        }

        return $this->chargeQris($payment);
    }

    /**
     * Batalkan semua QRIS pending sebelum order dibatalkan.
     *
     * Mengembalikan pesan konflik bila transaksi ternyata sudah lunas. Exception
     * dilempar bila status gateway tidak dapat dipastikan atau cancel gagal.
     */
    public function cancelPendingForOrder(Order $order): ?string
    {
        $provider = $this->gateway->name();

        $pendingPayments = Payment::query()
            ->where('order_id', $order->getKey())
            ->where('provider', $provider)
            ->where('status', PaymentStatus::Pending->value)
            ->latest('id')
            ->get();

        foreach ($pendingPayments as $payment) {
            $conflict = $this->cancelPendingPayment($payment);

            if ($conflict !== null) {
                return $conflict;
            }
        }

        return null;
    }

    /**
     * Refund penuh pembayaran yang sudah lunas.
     *
     * @return array{payment: Payment, activity_id: int}
     */
    public function refund(Order $order, User $refundedBy, string $reason): array
    {
        /** @var Payment $payment */
        $payment = DB::transaction(function () use ($order, $reason): Payment {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_status === PaymentStatus::Refunded) {
                abort(Response::HTTP_CONFLICT, 'Pembayaran pesanan ini sudah direfund.');
            }

            if ($lockedOrder->payment_status !== PaymentStatus::Paid) {
                abort(Response::HTTP_CONFLICT, 'Hanya pesanan yang sudah lunas yang dapat direfund.');
            }

            /** @var Payment|null $lockedPayment */
            $lockedPayment = $lockedOrder->payments()
                ->where('provider', $this->gateway->name())
                ->where('status', PaymentStatus::Paid->value)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($lockedPayment === null) {
                abort(Response::HTTP_CONFLICT, 'Pembayaran lunas untuk pesanan ini tidak ditemukan.');
            }

            try {
                $notification = $this->gateway->refund($lockedPayment, $reason);
            } catch (PaymentGatewayException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                throw new PaymentGatewayException('Gagal melakukan refund pembayaran.', previous: $exception);
            }

            $this->assertNotificationMatches($lockedPayment, $notification);

            if ($notification->status !== PaymentStatus::Refunded) {
                throw new PaymentGatewayException('Refund pembayaran belum dikonfirmasi oleh gateway.');
            }

            $refundId = $notification->raw['refund_chargeback_id']
                ?? $notification->raw['refund_id']
                ?? null;

            $this->applyNotification($lockedOrder, $lockedPayment, $notification);

            $lockedPayment->forceFill([
                'refund_reason' => $reason,
                'provider_refund_id' => is_scalar($refundId) && trim((string) $refundId) !== ''
                    ? mb_substr(trim((string) $refundId), 0, 64)
                    : null,
                'refund_response' => $notification->raw,
            ])->save();

            return $lockedPayment->refresh();
        });

        $activity = $this->activityLogger->recordRefund($refundedBy, $order, $payment, $reason);

        return [
            'payment' => $payment,
            'activity_id' => (int) $activity->getKey(),
        ];
    }

    private function cancelPendingPayment(Payment $payment): ?string
    {
        $this->syncNotification($payment, $this->fetchRemoteStatus($payment));

        /** @var Payment $refreshed */
        $refreshed = $payment->fresh();

        if ($refreshed->status->isSettled()) {
            return 'Pesanan sudah dibayar. Selesaikan refund sebelum membatalkan pesanan.';
        }

        if ($refreshed->status === PaymentStatus::Pending) {
            $this->syncNotification($payment, $this->cancelRemotePayment($payment));

            /** @var Payment $refreshed */
            $refreshed = $payment->fresh();

            if ($refreshed->status->isSettled()) {
                return 'Pesanan sudah dibayar. Selesaikan refund sebelum membatalkan pesanan.';
            }

            if ($refreshed->status !== PaymentStatus::Failed) {
                throw new PaymentGatewayException(
                    'Pembayaran QRIS belum berhasil dibatalkan. Pesanan tidak dibatalkan.',
                );
            }
        }

        if ($refreshed->status !== PaymentStatus::Failed) {
            throw new PaymentGatewayException(
                'Status pembayaran QRIS belum dapat dipastikan. Pesanan tidak dibatalkan.',
            );
        }

        return null;
    }

    /**
     * Jangan pernah membuat QR baru sebelum memastikan QR lama tidak sudah dibayar.
     * Jika masih pending, batalkan dulu agar tidak ada dua QR yang bisa dibayar.
     */
    private function replaceExpiredPayment(Order $order, Payment $payment): Payment
    {
        $this->syncNotification($payment, $this->fetchRemoteStatus($payment));

        /** @var Payment $refreshed */
        $refreshed = $payment->fresh();

        if ($refreshed->status->isSettled()) {
            abort(Response::HTTP_CONFLICT, 'Pesanan ini sudah dibayar. Muat ulang status pembayaran.');
        }

        if ($refreshed->status === PaymentStatus::Pending) {
            $this->syncNotification($payment, $this->cancelRemotePayment($payment));

            /** @var Payment $refreshed */
            $refreshed = $payment->fresh();

            if ($refreshed->status->isSettled()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan ini sudah dibayar. Muat ulang status pembayaran.');
            }

            if ($refreshed->status !== PaymentStatus::Failed) {
                throw new PaymentGatewayException(
                    'Pembayaran QRIS lama belum berhasil dibatalkan. Silakan coba lagi.',
                );
            }
        }

        if ($refreshed->status !== PaymentStatus::Failed) {
            throw new PaymentGatewayException(
                'Status pembayaran QRIS lama belum dapat dipastikan. Silakan coba lagi.',
            );
        }

        return $this->createQris($order);
    }

    private function chargeQris(Payment $payment): Payment
    {
        try {
            $charge = $this->gateway->createQris($payment);
        } catch (Throwable $exception) {
            $this->markFailed($payment, 'gateway_error');

            if ($exception instanceof PaymentGatewayException) {
                throw $exception;
            }

            throw new PaymentGatewayException('Gagal membuat pembayaran QRIS.', previous: $exception);
        }

        try {
            $this->storeChargeResult($payment, $charge);
        } catch (Throwable $exception) {
            $this->markFailed($payment, 'storage_error');

            throw new PaymentGatewayException('Gagal menyimpan hasil pembayaran QRIS.', previous: $exception);
        }

        return $payment->refresh();
    }

    private function fetchRemoteStatus(Payment $payment): PaymentNotification
    {
        try {
            return $this->gateway->fetchStatus($payment);
        } catch (PaymentGatewayException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PaymentGatewayException('Gagal memeriksa status pembayaran lama.', previous: $exception);
        }
    }

    private function cancelRemotePayment(Payment $payment): PaymentNotification
    {
        try {
            return $this->gateway->cancel($payment);
        } catch (PaymentGatewayException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PaymentGatewayException('Gagal membatalkan pembayaran lama.', previous: $exception);
        }
    }

    private function syncNotification(Payment $payment, PaymentNotification $notification): Payment
    {
        return DB::transaction(function () use ($payment, $notification): Payment {
            /** @var Order $order */
            $order = Order::query()
                ->whereKey($payment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNotificationMatches($lockedPayment, $notification);
            $this->applyNotification($order, $lockedPayment, $notification);

            return $lockedPayment->refresh();
        });
    }

    public function handleNotification(PaymentNotification $notification): ?PaymentWebhookResult
    {
        $provider = $this->gateway->name();

        /** @var Payment|null $lookup */
        $lookup = Payment::query()
            ->where('provider', $provider)
            ->where('provider_order_id', $notification->providerOrderId)
            ->first();

        if ($lookup === null) {
            return null;
        }

        return DB::transaction(function () use ($lookup, $notification, $provider): PaymentWebhookResult {
            /** @var Order $order */
            $order = Order::query()
                ->whereKey($lookup->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Payment $payment */
            $payment = Payment::query()
                ->whereKey($lookup->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNotificationMatches($payment, $notification);

            $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
                'payment_id' => $payment->getKey(),
                'provider' => $provider,
                'event_key' => $notification->eventKey($provider),
                'provider_order_id' => $notification->providerOrderId,
                'provider_transaction_id' => $notification->providerTransactionId,
                'status' => $notification->status->value,
                'payload' => json_encode($notification->raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return new PaymentWebhookResult($payment, duplicate: true, changed: false);
            }

            $changed = $this->applyNotification($order, $payment, $notification);

            return new PaymentWebhookResult($payment->refresh(), duplicate: false, changed: $changed);
        });
    }

    private function assertNotificationMatches(Payment $payment, PaymentNotification $notification): void
    {
        if ($notification->providerOrderId !== $payment->provider_order_id) {
            throw new InvalidPaymentNotificationException(
                'Order pembayaran tidak sesuai dengan transaksi sebelumnya.',
            );
        }

        if ($notification->amount !== $payment->amount) {
            throw new InvalidPaymentNotificationException(
                'Nominal notifikasi pembayaran tidak sesuai dengan tagihan.',
            );
        }

        if ($payment->provider_transaction_id !== null
            && $notification->providerTransactionId !== null
            && $payment->provider_transaction_id !== $notification->providerTransactionId) {
            throw new InvalidPaymentNotificationException(
                'ID transaksi pembayaran tidak sesuai dengan transaksi sebelumnya.',
            );
        }
    }

    private function storeChargeResult(Payment $payment, QrisChargeResult $charge): void
    {
        DB::transaction(function () use ($payment, $charge): void {
            Order::query()
                ->whereKey($payment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPayment->forceFill([
                'qr_string' => $charge->qrString,
                'qr_url' => $charge->qrUrl,
                'expires_at' => $charge->expiresAt,
                'gateway_response' => $charge->raw,
            ])->save();
        });
    }

    private function markFailed(Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            /** @var Order $order */
            $order = Order::query()
                ->whereKey($payment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->status !== PaymentStatus::Pending) {
                return;
            }

            $lockedPayment->forceFill([
                'status' => PaymentStatus::Failed,
                'failed_at' => now(),
                'failure_reason' => $reason,
            ])->save();

            $this->applyStatus($order, PaymentStatus::Failed, $lockedPayment);
        });
    }

    private function applyNotification(
        Order $order,
        Payment $payment,
        PaymentNotification $notification,
    ): bool {
        $target = $notification->status;

        if ($payment->status === $target) {
            return false;
        }

        if ($target === PaymentStatus::Pending && $payment->status === PaymentStatus::Failed) {
            return false;
        }

        if (! $payment->status->canTransitionTo($target)) {
            return false;
        }

        $attributes = ['status' => $target];

        if ($target === PaymentStatus::Paid) {
            $attributes['paid_at'] = $notification->paidAt ?? now();
            $attributes['refunded_at'] = null;
            $attributes['failed_at'] = null;
            $attributes['failure_reason'] = null;
            $attributes['provider_transaction_id'] = $payment->provider_transaction_id
                ?? $notification->providerTransactionId;
        }

        if ($target === PaymentStatus::Refunded) {
            $attributes['refunded_at'] = now();
        }

        if ($target === PaymentStatus::Failed) {
            $attributes['failed_at'] = now();
            $attributes['failure_reason'] = $notification->failureReason ?? 'gateway_rejected';
        }

        $payment->forceFill($attributes)->save();
        $this->applyStatus($order, $target, $payment);

        return true;
    }

    private function applyStatus(Order $order, PaymentStatus $target, Payment $payment): bool
    {
        if ($order->payment_status === $target) {
            return false;
        }

        if (! $order->payment_status->canTransitionTo($target)) {
            return false;
        }

        $previousStatus = $order->payment_status;

        $order->forceFill(['payment_status' => $target])->save();

        event(new PaymentStatusChanged($order, $payment, $previousStatus, $target));

        if ($target === PaymentStatus::Paid && $payment->method === 'qris') {
            event(new CashierPaymentReceived($order, $payment));
        }

        return true;
    }
}

<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\Payments\InvalidPaymentNotificationException;
use App\Exceptions\Payments\PaymentGatewayException;
use App\Models\Payment;
use App\Services\Payments\Data\PaymentNotification;
use App\Services\Payments\Data\QrisChargeResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Implementasi Midtrans Core API untuk QRIS dinamis ([10.2]).
 */
final class MidtransGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'midtrans';
    }

    public function createQris(Payment $payment): QrisChargeResult
    {
        $expiryMinutes = max(1, (int) config('payment.gateways.midtrans.qris_expiry_minutes', 15));

        $data = $this->sendRequest(
            method: 'post',
            path: '/v2/charge',
            errorContext: 'Gagal membuat QRIS',
            payload: [
                'payment_type' => 'qris',
                'transaction_details' => [
                    'order_id' => $payment->provider_order_id,
                    'gross_amount' => $payment->amount,
                ],
                'custom_expiry' => [
                    'expiry_duration' => $expiryMinutes,
                    'unit' => 'minute',
                ],
            ],
        );

        $qrUrl = $this->qrUrl($data);
        $qrString = $this->optionalString($data['qr_string'] ?? null);

        if ($qrUrl === null && $qrString === null) {
            throw new PaymentGatewayException('Midtrans tidak mengembalikan data QRIS.');
        }

        $notification = $this->notificationFromPayload($data);

        return new QrisChargeResult(
            providerOrderId: $notification->providerOrderId,
            qrString: $qrString,
            qrUrl: $qrUrl,
            expiresAt: CarbonImmutable::now()->addMinutes($expiryMinutes),
            raw: $data,
        );
    }

    public function fetchStatus(Payment $payment): PaymentNotification
    {
        $data = $this->sendRequest(
            method: 'get',
            path: '/v2/'.rawurlencode($payment->provider_order_id).'/status',
            errorContext: 'Gagal memeriksa status pembayaran',
        );

        return $this->notificationForPayment($data, $payment);
    }

    public function cancel(Payment $payment): PaymentNotification
    {
        $data = $this->sendRequest(
            method: 'post',
            path: '/v2/'.rawurlencode($payment->provider_order_id).'/cancel',
            errorContext: 'Gagal membatalkan pembayaran lama',
        );

        return $this->notificationForPayment($data, $payment);
    }

    public function refund(Payment $payment, string $reason): PaymentNotification
    {
        $data = $this->sendRequest(
            method: 'post',
            path: '/v2/'.rawurlencode($payment->provider_order_id).'/refund',
            errorContext: 'Gagal melakukan refund pembayaran',
            payload: [
                'refund_key' => 'RF-'.$payment->getKey(),
                'amount' => $payment->amount,
                'reason' => $reason,
            ],
        );

        $notification = $this->notificationForPayment($data, $payment);

        if ($notification->status !== PaymentStatus::Refunded) {
            throw new PaymentGatewayException('Midtrans belum mengonfirmasi refund pembayaran.');
        }

        return $notification;
    }

    public function parseNotification(Request $request): PaymentNotification
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->all();

        $orderId = trim((string) ($payload['order_id'] ?? ''));
        $statusCode = trim((string) ($payload['status_code'] ?? ''));
        $grossAmount = trim((string) ($payload['gross_amount'] ?? ''));
        $signature = trim((string) ($payload['signature_key'] ?? ''));

        if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $signature === '') {
            throw new InvalidPaymentNotificationException(
                'Payload notifikasi pembayaran tidak lengkap.',
                422,
            );
        }

        $serverKey = $this->configuredServerKey();

        if ($serverKey === '') {
            throw new InvalidPaymentNotificationException(
                'Server key Midtrans belum dikonfigurasi.',
                500,
            );
        }

        $expectedSignature = hash(
            'sha512',
            $orderId.$statusCode.$grossAmount.$serverKey,
        );

        if (! hash_equals($expectedSignature, $signature)) {
            throw new InvalidPaymentNotificationException(
                'Signature notifikasi pembayaran tidak valid.',
                401,
            );
        }

        return $this->notificationFromPayload($payload);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function sendRequest(
        string $method,
        string $path,
        string $errorContext,
        ?array $payload = null,
    ): array {
        $serverKey = $this->configuredServerKey();

        if ($serverKey === '') {
            throw new PaymentGatewayException('Server key Midtrans belum dikonfigurasi.');
        }

        try {
            $request = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->asJson()
                ->timeout(max(1, (int) config('payment.gateways.midtrans.timeout', 15)));

            $response = $method === 'get'
                ? $request->get($this->baseUrl().$path)
                : $request->post($this->baseUrl().$path, $payload ?? []);
        } catch (ConnectionException $exception) {
            throw new PaymentGatewayException(
                'Tidak dapat terhubung ke Midtrans. Silakan coba lagi.',
                previous: $exception,
            );
        }

        /** @var mixed $decoded */
        $decoded = $response->json();
        $data = is_array($decoded) ? $decoded : [];

        if (! $response->successful()) {
            $message = (string) ($data['status_message'] ?? 'Midtrans menolak permintaan pembayaran.');

            throw new PaymentGatewayException($errorContext.': '.$message);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function notificationForPayment(array $payload, Payment $payment): PaymentNotification
    {
        $notification = $this->notificationFromPayload($payload);

        if ($notification->providerOrderId !== $payment->provider_order_id) {
            throw new PaymentGatewayException('Respons Midtrans tidak memiliki order_id yang sesuai.');
        }

        return $notification;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function notificationFromPayload(array $payload): PaymentNotification
    {
        $orderId = trim((string) ($payload['order_id'] ?? ''));
        $grossAmount = trim((string) ($payload['gross_amount'] ?? ''));

        if ($orderId === '') {
            throw new PaymentGatewayException('Respons Midtrans tidak memiliki order_id.');
        }

        $amount = $this->amountToInteger($grossAmount);

        if ($amount <= 0) {
            throw new PaymentGatewayException('Nominal pembayaran Midtrans tidak valid.');
        }

        $transactionStatus = strtolower((string) ($payload['transaction_status'] ?? ''));

        $status = $this->mapStatus(
            $transactionStatus,
            strtolower((string) ($payload['fraud_status'] ?? '')),
        );

        $refundedAmount = match ($status) {
            PaymentStatus::Refunded => $amount,
            PaymentStatus::PartiallyPaid => $this->resolvePartialRefundAmount($payload),
            default => 0,
        };

        if ($status === PaymentStatus::PartiallyPaid && $refundedAmount >= $amount) {
            $status = PaymentStatus::Refunded;
            $refundedAmount = $amount;
        }

        return new PaymentNotification(
            providerOrderId: $orderId,
            providerTransactionId: $this->optionalString($payload['transaction_id'] ?? null),
            status: $status,
            amount: $amount,
            paidAt: $status === PaymentStatus::Paid
                ? $this->parseTime($payload['settlement_time'] ?? $payload['transaction_time'] ?? null)
                : null,
            failureReason: $status->isFailed() ? $transactionStatus : null,
            raw: $payload,
            refundedAmount: $refundedAmount,
        );
    }

    private function mapStatus(string $transactionStatus, string $fraudStatus): PaymentStatus
    {
        return match ($transactionStatus) {
            'settlement' => PaymentStatus::Paid,
            'capture' => match ($fraudStatus) {
                '', 'accept' => PaymentStatus::Paid,
                'challenge' => PaymentStatus::Pending,
                'deny', 'cancel' => PaymentStatus::Failed,
                default => throw new PaymentGatewayException('Status fraud Midtrans tidak dikenali.'),
            },
            'pending', 'authorize' => PaymentStatus::Pending,
            'deny', 'cancel', 'expire', 'failure' => PaymentStatus::Failed,
            'refund' => PaymentStatus::Refunded,
            'partial_refund' => PaymentStatus::PartiallyPaid,
            default => throw new PaymentGatewayException('Status transaksi Midtrans tidak dikenali.'),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolvePartialRefundAmount(array $payload): int
    {
        $direct = $payload['refund_amount'] ?? null;

        if (is_int($direct) || is_float($direct) || is_string($direct)) {
            $parsed = $this->amountToInteger((string) $direct);

            if ($parsed > 0) {
                return $parsed;
            }
        }

        $refunds = $payload['refunds'] ?? null;
        $sum = 0;

        if (is_array($refunds)) {
            foreach ($refunds as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $entryAmount = $entry['refund_amount'] ?? null;

                if (is_int($entryAmount) || is_float($entryAmount) || is_string($entryAmount)) {
                    $sum += max(0, $this->amountToInteger((string) $entryAmount));
                }
            }
        }

        if ($sum <= 0) {
            throw new InvalidPaymentNotificationException(
                'Nominal partial refund Midtrans tidak valid.',
                422,
            );
        }

        return $sum;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function qrUrl(array $data): ?string
    {
        $actions = $data['actions'] ?? null;

        if (! is_array($actions)) {
            return null;
        }

        foreach ($actions as $action) {
            if (! is_array($action) || ($action['name'] ?? null) !== 'generate-qr-code') {
                continue;
            }

            return $this->optionalString($action['url'] ?? null);
        }

        return null;
    }

    private function configuredServerKey(): string
    {
        return (string) config('payment.gateways.midtrans.server_key', '');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('payment.gateways.midtrans.base_url', 'https://api.sandbox.midtrans.com'), '/');
    }

    private function amountToInteger(string $grossAmount): int
    {
        if (! is_numeric($grossAmount)) {
            return 0;
        }

        return (int) round((float) $grossAmount);
    }

    private function optionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function parseTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}

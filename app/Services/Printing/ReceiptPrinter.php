<?php

namespace App\Services\Printing;

use App\Enums\PaymentStatus;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Kerangka pengiriman struk pembayaran ke print agent lokal ([10.13]).
 *
 * Belum dipanggil oleh alur pembayaran. Implementasi otomatis setelah pelanggan
 * membayar akan diaktifkan pada task berikutnya dengan men-dispatch PrintReceipt.
 */
final class ReceiptPrinter
{
    public function printReceipt(int $orderId, int $paymentId): void
    {
        if (! (bool) config('printing.enabled', false)) {
            return;
        }

        if (! (bool) config('printing.receipts_enabled', false)) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->with(['items', 'diningTable', 'openedBy'])
            ->find($orderId);

        if ($order === null) {
            return;
        }

        /** @var Payment|null $payment */
        $payment = Payment::query()
            ->whereKey($paymentId)
            ->where('order_id', $order->getKey())
            ->first();

        if ($payment === null || $payment->status !== PaymentStatus::Paid) {
            return;
        }

        $payload = $this->buildPayload($order, $payment);
        $receiptId = (string) $payload['ticket_id'];

        $request = Http::acceptJson()
            ->asJson()
            ->timeout((int) config('printing.timeout', 10))
            ->withHeaders(['Idempotency-Key' => $receiptId]);

        $token = (string) config('printing.agent_token', '');

        if ($token !== '') {
            $request->withToken($token);
        }

        $request
            ->post(
                (string) config('printing.agent_url'),
                $payload,
            )
            ->throw();

        Log::info('Print receipt sent to agent.', [
            'receipt_id' => $receiptId,
            'order_id' => $order->getKey(),
            'payment_id' => $payment->getKey(),
        ]);
    }

    /**
     * Bangun payload ESC-POS untuk struk resmi (jika ada payment lunas) atau bill sementara.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(Order $order, ?Payment $payment = null): array
    {
        $order->loadMissing(['items', 'diningTable', 'openedBy', 'outlet']);
        $setting = OperationalSetting::forOutlet((int) $order->outlet_id);

        $ticketId = $payment !== null
            ? $this->receiptId($order, $payment)
            : hash('sha256', implode('|', [
                'guest_check',
                $order->getKey(),
                (string) $order->updated_at->getTimestamp(),
            ]));

        return [
            'ticket_id' => $ticketId,
            'type' => $payment !== null ? 'receipt' : 'guest_check',
            'template' => (string) config('printing.templates.receipt'),
            'outlet' => [
                'id' => $order->outlet?->getKey(),
                'name' => PrintSanitizer::text($order->outlet !== null ? $order->outlet->name : 'JaMeja'),
                'address' => PrintSanitizer::text($order->outlet?->address),
                'phone' => PrintSanitizer::text($order->outlet?->phone),
                'receipt_contact' => PrintSanitizer::text($setting->receipt_contact),
                'receipt_header' => PrintSanitizer::text($setting->receipt_header),
                'receipt_footer' => PrintSanitizer::text($setting->receipt_footer),
            ],
            'printer' => [
                'type' => (string) config('printing.printer.type'),
                'width' => (string) config('printing.printer.width'),
                'font_a' => (string) config('printing.printer.font_a'),
            ],
            'order' => [
                'id' => $order->getKey(),
                'code' => PrintSanitizer::text($order->code),
                'notes' => PrintSanitizer::text($order->notes),
                'opened_via' => $order->opened_via,
                'created_at' => $order->created_at->toIso8601String(),
                'closed_at' => $order->closed_at?->toIso8601String(),
                'table' => [
                    'id' => $order->diningTable?->getKey(),
                    'code' => PrintSanitizer::text($order->diningTable?->code),
                    'name' => PrintSanitizer::text($order->diningTable?->name),
                ],
                'cashier' => $order->openedBy === null ? null : [
                    'id' => $order->openedBy->getKey(),
                    'name' => PrintSanitizer::text($order->openedBy->name),
                ],
                'subtotal' => $order->subtotal,
                'discount_amount' => $order->discount_amount,
                'service_charge_percent' => (float) $order->service_charge_percent,
                'service_charge_amount' => $order->service_charge_amount,
                'tax_percent' => (float) $order->tax_percent,
                'tax_amount' => $order->tax_amount,
                'rounding_increment' => $order->rounding_increment,
                'rounding_amount' => $order->rounding_amount,
                'total_amount' => $order->total_amount,
                'paid_amount' => $order->paid_amount,
                'remaining_amount' => $order->remainingAmount(),
            ],
            'payment' => $payment === null ? null : [
                'id' => $payment->getKey(),
                'provider' => $payment->provider,
                'method' => $payment->method,
                'status' => $payment->status->value,
                'status_label' => $payment->status->label(),
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'provider_transaction_id' => $payment->provider_transaction_id,
                'paid_at' => $payment->paid_at?->toIso8601String(),
            ],
            'items' => $order->items
                ->filter(fn (OrderItem $item): bool => $item->voided_at === null)
                ->sortBy('id')
                ->map(fn (OrderItem $item): array => [
                    'id' => $item->getKey(),
                    'menu_name' => PrintSanitizer::text($item->menu_name),
                    'unit_price' => $item->unit_price,
                    'quantity' => $item->quantity,
                    'line_total' => $item->line_total,
                    'notes' => PrintSanitizer::text($item->notes),
                ])
                ->values()
                ->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function receiptId(Order $order, Payment $payment): string
    {
        return hash('sha256', implode('|', [
            'receipt',
            $order->getKey(),
            $payment->getKey(),
        ]));
    }
}

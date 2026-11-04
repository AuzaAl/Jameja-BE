<?php

namespace App\Services\Printing;

use App\Enums\PaymentStatus;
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

        $receiptId = $this->receiptId($order, $payment);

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
                $this->payload($order, $payment, $receiptId),
            )
            ->throw();

        Log::info('Print receipt sent to agent.', [
            'receipt_id' => $receiptId,
            'order_id' => $order->getKey(),
            'payment_id' => $payment->getKey(),
        ]);
    }

    private function receiptId(Order $order, Payment $payment): string
    {
        return hash('sha256', implode('|', [
            'receipt',
            $order->getKey(),
            $payment->getKey(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Order $order, Payment $payment, string $receiptId): array
    {
        return [
            'ticket_id' => $receiptId,
            'type' => 'receipt',
            'template' => (string) config('printing.templates.receipt'),
            'printer' => [
                'type' => (string) config('printing.printer.type'),
                'width' => (string) config('printing.printer.width'),
                'font_a' => (string) config('printing.printer.font_a'),
            ],
            'order' => [
                'id' => $order->getKey(),
                'code' => $order->code,
                'notes' => $order->notes,
                'opened_via' => $order->opened_via,
                'created_at' => $order->created_at->toIso8601String(),
                'closed_at' => $order->closed_at?->toIso8601String(),
                'table' => [
                    'id' => $order->diningTable?->getKey(),
                    'code' => $order->diningTable?->code,
                    'name' => $order->diningTable?->name,
                ],
                'cashier' => $order->openedBy === null ? null : [
                    'id' => $order->openedBy->getKey(),
                    'name' => $order->openedBy->name,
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
            ],
            'payment' => [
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
                ->sortBy('id')
                ->map(fn (OrderItem $item): array => [
                    'id' => $item->getKey(),
                    'menu_name' => $item->menu_name,
                    'unit_price' => $item->unit_price,
                    'quantity' => $item->quantity,
                    'line_total' => $item->line_total,
                    'notes' => $item->notes,
                ])
                ->values()
                ->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}

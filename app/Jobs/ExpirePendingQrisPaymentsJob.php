<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Events\OperationalAlertTriggered;
use App\Events\PaymentStatusChanged;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExpirePendingQrisPaymentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $expiredPayments = Payment::query()
            ->where('method', 'qris')
            ->where('status', PaymentStatus::Pending->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->with('order.diningTable')
            ->limit(100)
            ->get();

        foreach ($expiredPayments as $payment) {
            $previous = $payment->status;

            $payment->forceFill([
                'status' => PaymentStatus::Failed,
                'failed_at' => now(),
                'failure_reason' => 'Kode QRIS telah kedaluwarsa.',
            ])->save();

            $order = $payment->order;
            if ($order === null) {
                continue;
            }

            if ($order->payment_status === PaymentStatus::Pending) {
                $order->forceFill([
                    'payment_status' => $order->paid_amount > 0
                        ? PaymentStatus::PartiallyPaid
                        : PaymentStatus::Unpaid,
                ])->save();
            }

            PaymentStatusChanged::dispatch($order, $payment, $previous, PaymentStatus::Failed);

            $tableCode = $order->diningTable->code;
            event(new OperationalAlertTriggered((int) $order->outlet_id, [
                'id' => 'payment.qris_expired:payment:'.$payment->id,
                'rule' => 'payment.qris_expired',
                'severity' => 'warning',
                'audience' => ['cashier'],
                'entity_type' => 'payment',
                'entity_id' => $payment->id,
                'table_id' => $order->dining_table_id,
                'table_code' => $tableCode,
                'order_id' => $order->id,
                'order_code' => $order->code,
                'title' => 'QRIS Tamu Kedaluwarsa',
                'message' => sprintf('Kode QRIS Meja %s kedaluwarsa. Tawarkan buat ulang atau pembayaran lain.', $tableCode),
                'elapsed_minutes' => 0,
                'threshold_minutes' => 0,
                'occurred_at' => now()->toIso8601String(),
            ]));
        }
    }
}

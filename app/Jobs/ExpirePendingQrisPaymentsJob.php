<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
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
            ->with('order')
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
        }
    }
}

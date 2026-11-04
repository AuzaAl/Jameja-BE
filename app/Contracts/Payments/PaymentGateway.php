<?php

namespace App\Contracts\Payments;

use App\Models\Payment;
use App\Services\Payments\Data\PaymentNotification;
use App\Services\Payments\Data\QrisChargeResult;
use Illuminate\Http\Request;

/**
 * Batas antara domain pembayaran dan provider gateway ([10.1]).
 *
 * Semua endpoint pembayaran dan webhook bergantung pada kontrak ini, sehingga
 * penggantian provider tidak mengubah service/controller domain.
 */
interface PaymentGateway
{
    public function name(): string;

    public function createQris(Payment $payment): QrisChargeResult;

    /**
     * Ambil status terbaru langsung dari gateway untuk rekonsiliasi transaksi.
     */
    public function fetchStatus(Payment $payment): PaymentNotification;

    /**
     * Batalkan transaksi yang masih pending agar tidak dapat dibayar lagi.
     */
    public function cancel(Payment $payment): PaymentNotification;

    /**
     * Kembalikan seluruh nominal pembayaran yang sudah lunas.
     */
    public function refund(Payment $payment, string $reason): PaymentNotification;

    public function parseNotification(Request $request): PaymentNotification;
}

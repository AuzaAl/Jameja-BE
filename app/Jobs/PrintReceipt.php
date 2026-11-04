<?php

namespace App\Jobs;

use App\Services\Printing\ReceiptPrinter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kerangka cetak struk pembayaran ([10.13]).
 *
 * Job ini sengaja belum di-dispatch dari alur pembayaran mana pun. Integrasi
 * cetak struk otomatis akan dilakukan pada task terpisah.
 */
final class PrintReceipt implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public int $orderId,
        public int $paymentId,
    ) {
        $this->onQueue((string) config('printing.queue', 'printing'));
    }

    public function handle(ReceiptPrinter $printer): void
    {
        $printer->printReceipt($this->orderId, $this->paymentId);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Print receipt failed.', [
            'order_id' => $this->orderId,
            'payment_id' => $this->paymentId,
            'error' => $exception->getMessage(),
        ]);
    }
}

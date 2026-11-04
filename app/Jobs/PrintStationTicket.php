<?php

namespace App\Jobs;

use App\Enums\Station;
use App\Services\Printing\TicketPrinter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mencetak tiket dapur/bar di background agar request order tetap cepat ([09.2]).
 */
final class PrintStationTicket implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    /**
     * @param  array<int, int>  $itemIds
     */
    public function __construct(
        public int $orderId,
        public string $station,
        public array $itemIds,
    ) {
        $this->onQueue((string) config('printing.queue', 'printing'));
    }

    public function handle(TicketPrinter $printer): void
    {
        $station = Station::tryFrom($this->station);

        if ($station === null) {
            return;
        }

        $printer->printStationTicket($this->orderId, $station, $this->itemIds);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Print station ticket failed.', [
            'order_id' => $this->orderId,
            'station' => $this->station,
            'item_ids' => $this->itemIds,
            'error' => $exception->getMessage(),
        ]);
    }
}

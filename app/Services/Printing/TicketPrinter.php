<?php

namespace App\Services\Printing;

use App\Enums\Station;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Mengirim tiket station ke print agent lokal lewat HTTP ([09.2]).
 */
final class TicketPrinter
{
    /**
     * @param  array<int, int>  $itemIds
     */
    public function printStationTicket(int $orderId, Station $station, array $itemIds): void
    {
        if (! (bool) config('printing.enabled', false)) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->with(['items', 'diningTable'])
            ->find($orderId);

        if ($order === null) {
            return;
        }

        /** @var Collection<int, OrderItem> $items */
        $items = $order->items
            ->whereIn('id', $itemIds)
            ->where('station', $station)
            ->sortBy('id')
            ->values();

        if ($items->isEmpty()) {
            return;
        }

        $ticketId = $this->ticketId($order, $station, $items);

        $request = Http::acceptJson()
            ->asJson()
            ->timeout((int) config('printing.timeout', 10))
            ->withHeaders(['Idempotency-Key' => $ticketId]);

        $token = (string) config('printing.agent_token', '');

        if ($token !== '') {
            $request->withToken($token);
        }

        $request
            ->post(
                (string) config('printing.agent_url'),
                $this->payload($order, $station, $items, $ticketId),
            )
            ->throw();

        Log::info('Print station ticket sent to agent.', [
            'ticket_id' => $ticketId,
            'order_id' => $order->getKey(),
            'station' => $station->value,
        ]);
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function ticketId(Order $order, Station $station, Collection $items): string
    {
        return hash('sha256', implode('|', [
            $order->getKey(),
            $station->value,
            $items->pluck('id')->implode(','),
        ]));
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return array<string, mixed>
     */
    private function payload(Order $order, Station $station, Collection $items, string $ticketId): array
    {
        return [
            'ticket_id' => $ticketId,
            'type' => 'station_ticket',
            'template' => (string) config('printing.templates.station_ticket'),
            'printer' => [
                'type' => (string) config('printing.printer.type'),
                'width' => (string) config('printing.printer.width'),
                'font_a' => (string) config('printing.printer.font_a'),
            ],
            'station' => [
                'value' => $station->value,
                'label' => $station->label(),
            ],
            'order' => [
                'id' => $order->getKey(),
                'code' => PrintSanitizer::text($order->code),
                'notes' => PrintSanitizer::text($order->notes),
                'created_at' => $order->created_at->toIso8601String(),
                'table' => [
                    'id' => $order->diningTable?->getKey(),
                    'code' => PrintSanitizer::text($order->diningTable?->code),
                    'name' => PrintSanitizer::text($order->diningTable?->name),
                ],
            ],
            'items' => $items->map(fn (OrderItem $item): array => [
                'id' => $item->getKey(),
                'menu_name' => PrintSanitizer::text($item->menu_name),
                'quantity' => $item->quantity,
                'notes' => PrintSanitizer::text($item->notes),
            ])->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}

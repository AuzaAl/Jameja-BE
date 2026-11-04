<?php

namespace App\Events;

use App\Enums\Station;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Http\Resources\OrderItemResource;
use App\Models\Order;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tiket pesanan yang sudah difilter untuk satu station KDS ([08.5], [08.6]).
 */
class StationOrderTicket implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, int>  $itemIds
     */
    public function __construct(
        public Order $order,
        public Station $station,
        public array $itemIds,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(RealtimeChannels::station($this->order->outlet_id, $this->station)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.ticket.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order->fresh(['items', 'diningTable']);

        if ($order === null) {
            return [];
        }

        $items = $order->items
            ->whereIn('id', $this->itemIds)
            ->where('station', $this->station)
            ->values();

        return [
            'order' => [
                'id' => $order->id,
                'code' => $order->code,
                'dining_table_id' => $order->dining_table_id,
                'dining_table_code' => $order->diningTable?->code,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'notes' => $order->notes,
                'created_at' => $order->created_at->toIso8601String(),
            ],
            'station' => $this->station->value,
            'station_label' => $this->station->label(),
            'items' => OrderItemResource::collection($items)->resolve(),
        ];
    }
}

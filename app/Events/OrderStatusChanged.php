<?php

namespace App\Events;

use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Perubahan status order untuk POS, waiter, dan KDS terkait ([08.6], [08.7]).
 */
class OrderStatusChanged implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
        public OrderStatus $previousStatus,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel(RealtimeChannels::orders($this->order->outlet_id)),
        ];

        $stations = $this->order->items()->distinct()->pluck('station');

        foreach ($stations as $station) {
            $station = $station instanceof Station ? $station : Station::from((string) $station);
            $channels[] = new PrivateChannel(RealtimeChannels::station($this->order->outlet_id, $station));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.status.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order->fresh(['items', 'openedBy']);

        return [
            'order' => $order !== null ? OrderResource::make($order)->resolve() : null,
            'previous_status' => $this->previousStatus->value,
            'previous_status_label' => $this->previousStatus->label(),
        ];
    }
}

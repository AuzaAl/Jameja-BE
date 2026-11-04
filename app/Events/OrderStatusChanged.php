<?php

namespace App\Events;

use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Http\Resources\OrderResource;
use App\Models\Order;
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
    use Dispatchable, InteractsWithSockets, SerializesModels;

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
            new PrivateChannel('outlet.'.$this->order->outlet_id.'.orders'),
        ];

        $stations = $this->order->items()->distinct()->pluck('station');

        foreach ($stations as $station) {
            $value = $station instanceof Station ? $station->value : (string) $station;
            $channels[] = new PrivateChannel('outlet.'.$this->order->outlet_id.'.kds.'.$value);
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

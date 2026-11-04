<?php

namespace App\Events;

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
 * Pesanan baru / item tambahan untuk layar POS ([08.6]).
 */
class OrderSubmitted implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, int>  $newItemIds
     */
    public function __construct(
        public Order $order,
        public array $newItemIds = [],
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(RealtimeChannels::orders($this->order->outlet_id)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.submitted';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order->fresh(['items', 'openedBy']);

        return [
            'order' => $order !== null ? OrderResource::make($order)->resolve() : null,
            'new_item_ids' => $this->newItemIds,
        ];
    }
}

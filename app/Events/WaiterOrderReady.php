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
 * Notifikasi ke waiter saat pesanan siap diantar ([11.4]).
 */
class WaiterOrderReady implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Order $order) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(RealtimeChannels::waiter($this->order->outlet_id))];
    }

    public function broadcastAs(): string
    {
        return 'waiter.order.ready';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order->fresh(['items', 'diningTable', 'openedBy']);
        $table = $order?->diningTable;
        $tableLabel = $table?->name ?: $table?->code;

        $message = $tableLabel !== null
            ? 'Pesanan '.$order->code.' untuk '.$tableLabel.' siap diantar.'
            : 'Pesanan '.$order->code.' siap diantar.';

        return [
            'order' => $order !== null ? OrderResource::make($order)->resolve() : null,
            'table' => [
                'id' => $table?->getKey(),
                'code' => $table?->code,
                'name' => $table?->name,
            ],
            'message' => $message,
            'ready_at' => ($order->updated_at ?? now())->toIso8601String(),
        ];
    }
}

<?php

namespace App\Events;

use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Models\Order;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\Channel;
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
     * @return array<int, Channel>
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

        if (is_string($this->order->qr_session_token) && $this->order->qr_session_token !== '') {
            $channels[] = new Channel(RealtimeChannels::qrSession($this->order->qr_session_token));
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
        $order = $this->order->fresh(['diningTable']);

        return [
            'order' => $order === null ? null : [
                'id' => $order->id,
                'outlet_id' => $order->outlet_id,
                'dining_table_id' => $order->dining_table_id,
                'dining_table' => $order->diningTable === null ? null : [
                    'id' => $order->diningTable->id,
                    'code' => $order->diningTable->code,
                    'name' => $order->diningTable->name,
                ],
                'code' => $order->code,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'payment_status' => $order->payment_status->value,
                'payment_status_label' => $order->payment_status->label(),
                'created_at' => $order->created_at->toIso8601String(),
                'updated_at' => $order->updated_at->toIso8601String(),
            ],
            'previous_status' => $this->previousStatus->value,
            'previous_status_label' => $this->previousStatus->label(),
        ];
    }
}

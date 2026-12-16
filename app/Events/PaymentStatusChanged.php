<?php

namespace App\Events;

use App\Enums\PaymentStatus;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Http\Resources\OrderResource;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Perubahan status pembayaran untuk POS dan layar meja ([10.5]).
 */
class PaymentStatusChanged implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
        public Payment $payment,
        public PaymentStatus $previousStatus,
        public PaymentStatus $status,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel(RealtimeChannels::orders($this->order->outlet_id)),
            new PrivateChannel(RealtimeChannels::tables($this->order->outlet_id)),
        ];

        if (is_string($this->order->qr_session_token) && $this->order->qr_session_token !== '') {
            $channels[] = new Channel(RealtimeChannels::qrSession($this->order->qr_session_token));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'payment.status.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order->fresh(['items', 'openedBy']);
        $payment = $this->payment->fresh();

        return [
            'order' => $order !== null ? OrderResource::make($order)->resolve() : null,
            'payment' => $payment !== null ? PaymentResource::make($payment)->resolve() : null,
            'previous_status' => $this->previousStatus->value,
            'previous_status_label' => $this->previousStatus->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
        ];
    }
}

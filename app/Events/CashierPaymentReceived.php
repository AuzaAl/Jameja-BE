<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Http\Resources\OrderResource;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Notifikasi ke kasir saat pelanggan menyelesaikan pembayaran QRIS ([10.14]).
 */
class CashierPaymentReceived implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
        public Payment $payment,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(RealtimeChannels::cashier($this->order->outlet_id))];
    }

    public function broadcastAs(): string
    {
        return 'cashier.payment.received';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order->fresh(['items', 'diningTable', 'openedBy']);
        $payment = $this->payment->fresh();
        $table = $order?->diningTable;
        $tableLabel = $table?->name ?: $table?->code;

        $message = $tableLabel !== null
            ? 'Pembayaran QRIS untuk '.$tableLabel.' sudah lunas.'
            : 'Pembayaran QRIS pesanan '.$order->code.' sudah lunas.';

        return [
            'order' => $order !== null ? OrderResource::make($order)->resolve() : null,
            'payment' => $payment !== null ? PaymentResource::make($payment)->resolve() : null,
            'table' => [
                'id' => $table?->getKey(),
                'code' => $table?->code,
                'name' => $table?->name,
            ],
            'message' => $message,
            'occurred_at' => ($payment->paid_at ?? now())->toIso8601String(),
        ];
    }
}

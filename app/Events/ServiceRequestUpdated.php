<?php

namespace App\Events;

use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Http\Resources\ServiceRequestResource;
use App\Models\ServiceRequest;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Perubahan status permintaan layanan meja ([11.15], [11.16]).
 */
class ServiceRequestUpdated implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public ServiceRequest $serviceRequest,
        public ServiceRequestStatus $previousStatus,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $outletId = (int) $this->serviceRequest->outlet_id;
        $targetChannel = $this->serviceRequest->type === ServiceRequestType::RequestBill
            ? RealtimeChannels::cashier($outletId)
            : RealtimeChannels::waiter($outletId);

        $channels = [
            new PrivateChannel(RealtimeChannels::tables($outletId)),
            new PrivateChannel($targetChannel),
        ];

        $this->serviceRequest->loadMissing('order');
        $qrSessionToken = $this->serviceRequest->order?->qr_session_token;

        if (is_string($qrSessionToken) && $qrSessionToken !== '') {
            $channels[] = new Channel(RealtimeChannels::qrSession($qrSessionToken));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'service.request.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $serviceRequest = $this->serviceRequest->fresh(['diningTable', 'order', 'handledBy']);

        return [
            'request' => $serviceRequest !== null
                ? ServiceRequestResource::make($serviceRequest)->resolve()
                : null,
            'previous_status' => $this->previousStatus->value,
            'previous_status_label' => $this->previousStatus->label(),
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}

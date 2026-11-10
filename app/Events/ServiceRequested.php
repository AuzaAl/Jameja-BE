<?php

namespace App\Events;

use App\Enums\ServiceRequestType;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Http\Resources\ServiceRequestResource;
use App\Models\ServiceRequest;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Notifikasi panggil pelayan atau permintaan bill dari QR meja ([11.15], [11.16]).
 */
class ServiceRequested implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public ServiceRequest $serviceRequest) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $outletId = (int) $this->serviceRequest->outlet_id;
        $targetChannel = $this->serviceRequest->type === ServiceRequestType::RequestBill
            ? RealtimeChannels::cashier($outletId)
            : RealtimeChannels::waiter($outletId);

        return [
            new PrivateChannel(RealtimeChannels::tables($outletId)),
            new PrivateChannel($targetChannel),
        ];
    }

    public function broadcastAs(): string
    {
        return 'service.requested';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $serviceRequest = $this->serviceRequest->fresh(['diningTable', 'order', 'handledBy']);

        if ($serviceRequest === null) {
            return [
                'request' => null,
                'message' => 'Permintaan layanan meja diterima.',
                'occurred_at' => now()->toIso8601String(),
            ];
        }

        $table = $serviceRequest->diningTable;
        $tableLabel = $table?->name ?: $table?->code ?: 'Meja';

        $message = $serviceRequest->type === ServiceRequestType::RequestBill
            ? sprintf('Meja %s meminta bill.', $tableLabel)
            : sprintf('Meja %s memanggil pelayan.', $tableLabel);

        return [
            'request' => ServiceRequestResource::make($serviceRequest)->resolve(),
            'table' => [
                'id' => $table?->getKey(),
                'code' => $table?->code,
                'name' => $table?->name,
            ],
            'session_id' => $serviceRequest->order_id,
            'message' => $message,
            'occurred_at' => $serviceRequest->created_at->toIso8601String(),
        ];
    }
}

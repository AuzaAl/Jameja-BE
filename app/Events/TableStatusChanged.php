<?php

namespace App\Events;

use App\Enums\DiningTableStatus;
use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Models\DiningTable;
use App\Models\Order;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Perubahan status meja untuk table view kasir/waiter ([07.5]).
 */
class TableStatusChanged implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public DiningTable $table,
        public DiningTableStatus $previousStatus,
        public ?Order $session = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(RealtimeChannels::tables($this->table->outlet_id)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'table.status.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'table' => [
                'id' => $this->table->id,
                'code' => $this->table->code,
                'name' => $this->table->name,
                'status' => $this->table->status->value,
                'status_label' => $this->table->status->label(),
            ],
            'outlet_id' => $this->table->outlet_id,
            'previous_status' => $this->previousStatus->value,
            'session_id' => $this->session?->getKey(),
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}

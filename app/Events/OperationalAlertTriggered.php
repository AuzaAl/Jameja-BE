<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcasts deduplicated SLA or operational alerts (overdue paid table, ready order, expired QRIS)
 * to the relevant staff channels.
 */
class OperationalAlertTriggered implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $alert
     */
    public function __construct(
        public int $outletId,
        public array $alert,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $audiences = is_array($this->alert['audience'] ?? null) ? $this->alert['audience'] : [];
        $channels = [];

        if (in_array('cashier', $audiences, true)) {
            $channels[] = new PrivateChannel(RealtimeChannels::cashier($this->outletId));
        }
        if (in_array('waiter', $audiences, true)) {
            $channels[] = new PrivateChannel(RealtimeChannels::waiter($this->outletId));
        }
        if ($channels === []) {
            $channels[] = new PrivateChannel(RealtimeChannels::tables($this->outletId));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'operational.alert';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'alert' => $this->alert,
            'outlet_id' => $this->outletId,
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}

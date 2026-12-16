<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsOnRealtimeQueue;
use App\Models\Menu;
use App\Support\RealtimeChannels;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast perubahan ketersediaan menu (tersedia / habis) secara real-time
 * ke layar POS, Waiter, dan Customer QR.
 */
class MenuAvailabilityChanged implements ShouldBroadcast
{
    use BroadcastsOnRealtimeQueue, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Menu $menu) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel(RealtimeChannels::catalogMenu()),
        ];
    }

    public function broadcastAs(): string
    {
        return 'menu.availability.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'menu_id' => $this->menu->id,
            'name' => $this->menu->name,
            'is_available' => (bool) $this->menu->is_available,
            'is_sold_out' => ! $this->menu->is_available,
            'updated_at' => now()->toIso8601String(),
        ];
    }
}

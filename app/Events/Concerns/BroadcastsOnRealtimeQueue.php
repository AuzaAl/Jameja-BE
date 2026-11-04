<?php

namespace App\Events\Concerns;

/**
 * Semua event realtime harus diproses worker, bukan di request API ([09.2]).
 */
trait BroadcastsOnRealtimeQueue
{
    public bool $afterCommit = true;

    public function broadcastQueue(): string
    {
        return (string) config('realtime.queue', 'realtime');
    }
}

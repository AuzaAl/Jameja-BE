<?php

namespace App\Jobs;

use App\Events\OperationalAlertTriggered;
use App\Models\Outlet;
use App\Services\Alerts\OperationalAlertService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Evaluates SLA alerts every minute and broadcasts each rule+entity+severity level once
 * via cache deduplication to avoid spamming staff devices.
 */
class CheckOperationalAlertsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(OperationalAlertService $alertService): void
    {
        $outletIds = Outlet::query()->where('is_active', true)->pluck('id');

        foreach ($outletIds as $outletId) {
            $alerts = $alertService->activeForOutlet((int) $outletId);

            foreach ($alerts as $alert) {
                $dedupKey = sprintf(
                    'operational_alert:sent:%s:%s:%s:%s:%s',
                    $alert['rule'],
                    $alert['entity_type'],
                    (string) $alert['entity_id'],
                    $alert['severity'],
                    $alert['occurred_at'],
                );

                // Cache::add is atomic on Redis: only broadcast once per severity level until TTL expires.
                if (! Cache::add($dedupKey, true, now()->addHours(2))) {
                    continue;
                }

                event(new OperationalAlertTriggered((int) $outletId, $alert));
            }
        }
    }
}

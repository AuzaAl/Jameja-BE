<?php

namespace App\Services\Alerts;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Enums\Station;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\ServiceRequest;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

/**
 * Computes active SLA-based operational alerts directly from current database state.
 * Keeps alerts always accurate after refresh and clears them automatically once resolved.
 */
final class OperationalAlertService
{
    /**
     * @param  list<string>  $audiences  Filter by audience ('cashier', 'waiter', 'supervisor'). Empty = all.
     * @return list<array{
     *     id: string,
     *     rule: string,
     *     severity: string,
     *     audience: list<string>,
     *     entity_type: string,
     *     entity_id: int,
     *     table_id: int|null,
     *     table_code: string|null,
     *     order_id: int|null,
     *     order_code: string|null,
     *     title: string,
     *     message: string,
     *     elapsed_minutes: int,
     *     threshold_minutes: int,
     *     occurred_at: string
     * }>
     */
    public function activeForOutlet(int $outletId, array $audiences = []): array
    {
        $now = now();
        $prefs = OperationalSetting::forOutlet($outletId)->resolvedNotificationPreferences();

        /** @var list<array{
         *     id: string,
         *     rule: string,
         *     severity: string,
         *     audience: list<string>,
         *     entity_type: string,
         *     entity_id: int,
         *     table_id: int|null,
         *     table_code: string|null,
         *     order_id: int|null,
         *     order_code: string|null,
         *     title: string,
         *     message: string,
         *     elapsed_minutes: int,
         *     threshold_minutes: int,
         *     occurred_at: string
         * }> $alerts
         */
        $alerts = [];

        $this->collectTableAlerts($outletId, $now, $prefs, $alerts);
        $this->collectOrderAlerts($outletId, $now, $prefs, $alerts);
        $this->collectServiceRequestAlerts($outletId, $now, $prefs, $alerts);

        if ($audiences !== []) {
            $alerts = array_values(array_filter(
                $alerts,
                static fn (array $alert): bool => count(array_intersect($alert['audience'], $audiences)) > 0,
            ));
        }

        usort($alerts, static function (array $a, array $b): int {
            $rank = static fn (string $sev): int => match ($sev) {
                'critical' => 0,
                'warning' => 1,
                default => 2,
            };

            $cmp = $rank($a['severity']) <=> $rank($b['severity']);

            return $cmp !== 0 ? $cmp : ($b['elapsed_minutes'] <=> $a['elapsed_minutes']);
        });

        return $alerts;
    }

    /**
     * @param  array<string, mixed>  $prefs
     * @param  list<array<string, mixed>>  $alerts
     */
    private function collectTableAlerts(int $outletId, Carbon $now, array $prefs, array &$alerts): void
    {
        $paidThreshold = max(1, (int) $prefs['paidUnclosedMinutes']);
        $idleThreshold = max(1, (int) $prefs['idleOccupiedMinutes']);
        $paymentThreshold = max(1, (int) $prefs['paymentOverdueMinutes']);

        /** @var Collection<int, DiningTable> $tables */
        $tables = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->where('is_active', true)
            ->whereIn('status', [
                DiningTableStatus::Paid->value,
                DiningTableStatus::Occupied->value,
                DiningTableStatus::Payment->value,
            ])
            ->with('activeOrder')
            ->get();

        foreach ($tables as $table) {
            $since = $table->status_changed_at ?? $table->updated_at;
            if ($since === null) {
                continue;
            }

            $elapsed = max(0, (int) $since->diffInMinutes($now));
            $tableLabel = $table->code;
            $order = $table->activeOrder;

            if ($table->status === DiningTableStatus::Paid && $elapsed >= $paidThreshold) {
                $alerts[] = [
                    'id' => 'table.paid_overdue:table:'.$table->id,
                    'rule' => 'table.paid_overdue',
                    'severity' => $elapsed >= $paidThreshold * 2 ? 'critical' : 'warning',
                    'audience' => ['cashier', 'waiter', 'supervisor'],
                    'entity_type' => 'table',
                    'entity_id' => $table->id,
                    'table_id' => $table->id,
                    'table_code' => $tableLabel,
                    'order_id' => $order?->id,
                    'order_code' => $order?->code,
                    'title' => 'Meja Lunas Belum Ditutup',
                    'message' => sprintf('Meja %s sudah lunas %d menit lalu dan belum ditutup atau dibersihkan.', $tableLabel, $elapsed),
                    'elapsed_minutes' => $elapsed,
                    'threshold_minutes' => $paidThreshold,
                    'occurred_at' => $since->toIso8601String(),
                ];
            } elseif (
                $table->status === DiningTableStatus::Occupied
                && $elapsed >= $idleThreshold
                && ($order === null || (int) $order->total_amount === 0)
            ) {
                $alerts[] = [
                    'id' => 'table.idle_no_order:table:'.$table->id,
                    'rule' => 'table.idle_no_order',
                    'severity' => $elapsed >= $idleThreshold * 2 ? 'warning' : 'info',
                    'audience' => ['waiter', 'supervisor'],
                    'entity_type' => 'table',
                    'entity_id' => $table->id,
                    'table_id' => $table->id,
                    'table_code' => $tableLabel,
                    'order_id' => $order?->id,
                    'order_code' => $order?->code,
                    'title' => 'Meja Belum Memesan',
                    'message' => sprintf('Meja %s terbuka %d menit tanpa pesanan. Tawarkan bantuan menu ke tamu.', $tableLabel, $elapsed),
                    'elapsed_minutes' => $elapsed,
                    'threshold_minutes' => $idleThreshold,
                    'occurred_at' => $since->toIso8601String(),
                ];
            } elseif ($table->status === DiningTableStatus::Payment && $elapsed >= $paymentThreshold) {
                $alerts[] = [
                    'id' => 'table.payment_overdue:table:'.$table->id,
                    'rule' => 'table.payment_overdue',
                    'severity' => $elapsed >= $paymentThreshold * 2 ? 'critical' : 'warning',
                    'audience' => ['cashier', 'supervisor'],
                    'entity_type' => 'table',
                    'entity_id' => $table->id,
                    'table_id' => $table->id,
                    'table_code' => $tableLabel,
                    'order_id' => $order?->id,
                    'order_code' => $order?->code,
                    'title' => 'Menunggu Pembayaran Lama',
                    'message' => sprintf('Meja %s menunggu pembayaran selama %d menit.', $tableLabel, $elapsed),
                    'elapsed_minutes' => $elapsed,
                    'threshold_minutes' => $paymentThreshold,
                    'occurred_at' => $since->toIso8601String(),
                ];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $prefs
     * @param  list<array<string, mixed>>  $alerts
     */
    private function collectOrderAlerts(int $outletId, Carbon $now, array $prefs, array &$alerts): void
    {
        $readyThreshold = max(1, (int) $prefs['readyOverdueMinutes']);
        $kitchenThreshold = max(1, (int) $prefs['prepOverdueKitchenMinutes']);
        $barThreshold = max(1, (int) $prefs['prepOverdueBarMinutes']);

        /** @var Collection<int, Order> $orders */
        $orders = Order::query()
            ->where('outlet_id', $outletId)
            ->whereIn('status', [OrderStatus::Ready->value, OrderStatus::Preparing->value])
            ->with([
                'diningTable',
                'items' => fn ($q) => $q->whereNull('voided_at'),
            ])
            ->get();

        foreach ($orders as $order) {
            $since = $order->status_changed_at ?? $order->updated_at;
            $elapsed = max(0, (int) $since->diffInMinutes($now));
            $tableCode = $order->diningTable->code;

            if ($order->status === OrderStatus::Ready && $elapsed >= $readyThreshold) {
                $alerts[] = [
                    'id' => 'order.ready_overdue:order:'.$order->id,
                    'rule' => 'order.ready_overdue',
                    'severity' => $elapsed >= $readyThreshold * 2 ? 'critical' : 'warning',
                    'audience' => ['waiter', 'supervisor'],
                    'entity_type' => 'order',
                    'entity_id' => $order->id,
                    'table_id' => $order->dining_table_id,
                    'table_code' => $tableCode,
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'title' => 'Pesanan Siap Belum Diantar',
                    'message' => sprintf('Pesanan Meja %s siap sejak %d menit lalu dan belum diantar.', $tableCode, $elapsed),
                    'elapsed_minutes' => $elapsed,
                    'threshold_minutes' => $readyThreshold,
                    'occurred_at' => $since->toIso8601String(),
                ];
            } elseif ($order->status === OrderStatus::Preparing) {
                $hasKitchen = $order->items->contains(fn ($item): bool => $item->station === Station::Kitchen);
                $hasBar = $order->items->contains(fn ($item): bool => $item->station === Station::Bar);
                $threshold = $hasKitchen ? $kitchenThreshold : ($hasBar ? $barThreshold : $kitchenThreshold);
                $stationLabel = $hasKitchen && $hasBar ? 'Dapur dan Bar' : ($hasBar ? 'Bar' : 'Dapur');

                if ($elapsed >= $threshold) {
                    $alerts[] = [
                        'id' => 'order.prep_overdue:order:'.$order->id,
                        'rule' => 'order.prep_overdue',
                        'severity' => $elapsed >= $threshold * 2 ? 'critical' : 'warning',
                        'audience' => ['waiter', 'supervisor'],
                        'entity_type' => 'order',
                        'entity_id' => $order->id,
                        'table_id' => $order->dining_table_id,
                        'table_code' => $tableCode,
                        'order_id' => $order->id,
                        'order_code' => $order->code,
                        'title' => 'Persiapan Melewati SLA',
                        'message' => sprintf('Pesanan Meja %s di %s sudah %d menit belum siap.', $tableCode, $stationLabel, $elapsed),
                        'elapsed_minutes' => $elapsed,
                        'threshold_minutes' => $threshold,
                        'occurred_at' => $since->toIso8601String(),
                    ];
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $prefs
     * @param  list<array<string, mixed>>  $alerts
     */
    private function collectServiceRequestAlerts(int $outletId, Carbon $now, array $prefs, array &$alerts): void
    {
        $srThreshold = max(1, (int) $prefs['serviceRequestOverdueMinutes']);

        /** @var Collection<int, ServiceRequest> $requests */
        $requests = ServiceRequest::query()
            ->where('outlet_id', $outletId)
            ->where('status', ServiceRequestStatus::Pending->value)
            ->with(['diningTable', 'order'])
            ->get();

        foreach ($requests as $sr) {
            $elapsed = max(0, (int) $sr->created_at->diffInMinutes($now));
            if ($elapsed < $srThreshold) {
                continue;
            }

            $isBill = $sr->type === ServiceRequestType::RequestBill;
            $tableCode = $sr->diningTable->code;

            $alerts[] = [
                'id' => 'service_request.overdue:service_request:'.$sr->id,
                'rule' => 'service_request.overdue',
                'severity' => $elapsed >= $srThreshold * 2 ? 'critical' : 'warning',
                'audience' => $isBill ? ['cashier', 'supervisor'] : ['waiter', 'supervisor'],
                'entity_type' => 'service_request',
                'entity_id' => $sr->id,
                'table_id' => $sr->dining_table_id,
                'table_code' => $tableCode,
                'order_id' => $sr->order_id,
                'order_code' => $sr->order?->code,
                'title' => $isBill ? 'Minta Bill Belum Direspon' : 'Panggilan Tamu Belum Direspon',
                'message' => sprintf(
                    'Meja %s %s sejak %d menit lalu.',
                    $tableCode,
                    $isBill ? 'meminta bill' : 'memanggil pelayan',
                    $elapsed,
                ),
                'elapsed_minutes' => $elapsed,
                'threshold_minutes' => $srThreshold,
                'occurred_at' => $sr->created_at->toIso8601String(),
            ];
        }
    }
}

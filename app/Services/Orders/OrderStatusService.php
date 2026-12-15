<?php

namespace App\Services\Orders;

use App\Enums\DiningTableStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceRequestStatus;
use App\Enums\Station;
use App\Enums\TableGroupStatus;
use App\Events\OrderStatusChanged;
use App\Events\ServiceRequestUpdated;
use App\Events\TableStatusChanged;
use App\Events\WaiterOrderReady;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ServiceRequest;
use App\Models\TableGroup;
use App\Models\User;
use App\Services\Audit\SensitiveActionLogger;
use App\Services\Payments\PaymentService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengatur status operasional order dan pembatalan ([08.7]-[08.9]).
 */
final class OrderStatusService
{
    public function __construct(
        private readonly SensitiveActionLogger $activityLogger,
        private readonly PaymentService $payments,
    ) {}

    /**
     * @param  array<int, Station>|null  $stations  Null berarti semua station (staff dengan orders.edit).
     */
    public function transition(Order $order, OrderStatus $target, ?array $stations = null): Order
    {
        $result = DB::transaction(function () use ($order, $target, $stations): array {
            $lockedTable = $this->lockTableForOrder($order);

            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($target, [OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Served], true)) {
                abort(Response::HTTP_CONFLICT, 'Status tersebut harus diubah melalui endpoint pembayaran atau pembatalan.');
            }

            if (! $lockedOrder->status->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan sudah tidak aktif.');
            }

            if ($lockedOrder->status !== $target && ! $lockedOrder->status->canTransitionTo($target)) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Perpindahan status pesanan dari %s ke %s tidak sah.',
                    $lockedOrder->status->label(),
                    $target->label(),
                ));
            }

            $itemTarget = match ($target) {
                OrderStatus::Preparing => OrderItemStatus::Preparing,
                OrderStatus::Ready => OrderItemStatus::Ready,
                default => OrderItemStatus::Served,
            };

            $itemQuery = $lockedOrder->items()->whereNull('voided_at')->lockForUpdate();

            if ($stations !== null) {
                $itemQuery->whereIn('station', array_map(
                    fn (Station $station): string => $station->value,
                    $stations,
                ));
            }

            /** @var Collection<int, OrderItem> $items */
            $items = $itemQuery->get();

            if ($stations !== null && $items->isEmpty()) {
                abort(Response::HTTP_FORBIDDEN, 'Tidak ada item dari station Anda pada pesanan ini.');
            }

            foreach ($items as $item) {
                if ($item->status === $itemTarget) {
                    continue;
                }

                if ($itemTarget === OrderItemStatus::Served) {
                    $item->forceFill(['status' => OrderItemStatus::Served])->save();

                    continue;
                }

                if ($item->status->canTransitionTo($itemTarget)) {
                    $item->forceFill(['status' => $itemTarget])->save();
                }
            }

            $previousOrderStatus = $lockedOrder->status;
            $previousTableStatus = $lockedTable->status;

            $derivedStatus = $items->isEmpty() && $stations === null
                ? $target
                : $this->deriveOrderStatus($lockedOrder);

            $nextOrderStatus = $previousOrderStatus;
            if ($derivedStatus !== $previousOrderStatus && $previousOrderStatus->canTransitionTo($derivedStatus)) {
                $nextOrderStatus = $derivedStatus;
            }

            if ($nextOrderStatus === $previousOrderStatus) {
                return [
                    'order' => $lockedOrder->fresh(),
                    'previous_order_status' => $previousOrderStatus,
                    'previous_table_status' => $previousTableStatus,
                    'changed' => false,
                    'table_changed' => false,
                ];
            }

            $targetTableStatus = $lockedOrder->payment_status === PaymentStatus::Paid
                ? DiningTableStatus::Paid
                : match ($nextOrderStatus) {
                    OrderStatus::Preparing => DiningTableStatus::Processing,
                    OrderStatus::Ready => DiningTableStatus::Ready,
                    default => DiningTableStatus::Payment,
                };

            $lockedOrder->forceFill(['status' => $nextOrderStatus])->save();

            $tableChanged = $lockedTable->status !== $targetTableStatus;

            if ($tableChanged) {
                $lockedTable->update(['status' => $targetTableStatus]);
            }

            $otherGroupTables = [];
            if ($tableChanged && $lockedOrder->table_group_id !== null) {
                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $lockedOrder->table_group_id)
                    ->where('id', '!=', $lockedTable->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($otherTables as $otherTable) {
                    $otherPrev = $otherTable->status;
                    if ($otherPrev !== $targetTableStatus) {
                        $otherTable->update(['status' => $targetTableStatus]);
                        $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrev];
                    }
                }
            }

            return [
                'order' => $lockedOrder->fresh(),
                'table' => $lockedTable->fresh(),
                'previous_order_status' => $previousOrderStatus,
                'previous_table_status' => $previousTableStatus,
                'changed' => true,
                'table_changed' => $tableChanged,
                'other_group_tables' => $otherGroupTables,
            ];
        });

        /** @var Order $updatedOrder */
        $updatedOrder = $result['order'];

        if ($result['changed']) {
            event(new OrderStatusChanged($updatedOrder, $result['previous_order_status']));

            if ($updatedOrder->status === OrderStatus::Ready) {
                event(new WaiterOrderReady($updatedOrder));
            }
        }

        if ($result['table_changed']) {
            /** @var DiningTable $table */
            $table = $result['table'];
            event(new TableStatusChanged($table, $result['previous_table_status'], $updatedOrder));
        }

        foreach ($result['other_group_tables'] ?? [] as $item) {
            event(new TableStatusChanged($item['table'], $item['previous'], $updatedOrder));
        }

        return $updatedOrder->load(['items', 'openedBy', 'diningTable']);
    }

    private function deriveOrderStatus(Order $order): OrderStatus
    {
        /** @var Collection<int, OrderItem> $items */
        $items = $order->items()->whereNull('voided_at')->get(['id', 'status']);

        if ($items->isEmpty()) {
            return $order->status;
        }

        $statuses = $items->pluck('status');

        if ($statuses->every(fn (OrderItemStatus $status): bool => $status === OrderItemStatus::Served)) {
            return OrderStatus::Served;
        }

        if ($statuses->every(fn (OrderItemStatus $status): bool => in_array($status, [OrderItemStatus::Ready, OrderItemStatus::Served], true))) {
            return OrderStatus::Ready;
        }

        if ($statuses->contains(fn (OrderItemStatus $status): bool => in_array($status, [OrderItemStatus::Preparing, OrderItemStatus::Ready, OrderItemStatus::Served], true))) {
            return OrderStatus::Preparing;
        }

        return OrderStatus::New;
    }

    /**
     * @param  array{authorizer_id: int, authorizer_name: string}|null  $authorizer
     * @return array{order: Order, activity_id: int}
     */
    public function cancel(
        Order $order,
        User $cancelledBy,
        string $reason,
        ?array $authorizer = null,
    ): array {
        if (
            $order->status->canBeCancelled()
            && $order->payment_status !== PaymentStatus::Paid
            && (int) $order->paid_amount === 0
        ) {
            $preflightConflict = $this->payments->cancelPendingForOrder($order);

            if ($preflightConflict !== null) {
                abort(Response::HTTP_CONFLICT, $preflightConflict);
            }
        }

        $conflict = null;

        /** @var array{order: Order, table: DiningTable, previous_order_status: OrderStatus, previous_table_status: DiningTableStatus, table_changed: bool, other_group_tables: list<array{table: DiningTable, previous: DiningTableStatus}>, cancelled_requests: Collection<int, ServiceRequest>}|null $result */
        $result = DB::transaction(function () use ($order, $cancelledBy, &$conflict): ?array {
            $lockedTable = $this->lockTableForOrder($order);

            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedOrder->status->canBeCancelled()) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Pesanan berstatus %s tidak dapat dibatalkan.',
                    $lockedOrder->status->label(),
                ));
            }

            if ($lockedOrder->payment_status === PaymentStatus::Paid) {
                $conflict = 'Pesanan sudah dibayar. Selesaikan refund sebelum membatalkan pesanan.';

                return null;
            }

            if ((int) $lockedOrder->paid_amount > 0) {
                $conflict = 'Pesanan sudah menerima pembayaran sebagian. Selesaikan refund sebelum membatalkan pesanan.';

                return null;
            }

            if ($lockedOrder->payments()->where('status', PaymentStatus::Pending->value)->exists()) {
                $conflict = 'Masih ada pembayaran pending baru. Selesaikan pembayaran sebelum membatalkan pesanan.';

                return null;
            }

            $previousOrderStatus = $lockedOrder->status;
            $previousTableStatus = $lockedTable->status;
            $otherGroupTables = [];

            if ($lockedOrder->table_group_id !== null) {
                TableGroup::query()
                    ->whereKey($lockedOrder->table_group_id)
                    ->lockForUpdate()
                    ->update([
                        'status' => TableGroupStatus::Closed,
                        'closed_at' => now(),
                    ]);

                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $lockedOrder->table_group_id)
                    ->where('id', '!=', $lockedTable->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($otherTables as $otherTable) {
                    $otherPrev = $otherTable->status;
                    $otherTable->update([
                        'table_group_id' => null,
                        'status' => DiningTableStatus::Available,
                    ]);
                    $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrev];
                }

                $lockedTable->table_group_id = null;
                $lockedOrder->table_group_id = null;
            }

            $affectedTableIds = array_values(array_unique([
                (int) $lockedTable->getKey(),
                ...array_map(fn (array $item): int => (int) $item['table']->getKey(), $otherGroupTables),
            ]));

            /** @var Collection<int, ServiceRequest> $cancelledRequests */
            $cancelledRequests = ServiceRequest::query()
                ->whereIn('dining_table_id', $affectedTableIds)
                ->where('status', ServiceRequestStatus::Pending->value)
                ->lockForUpdate()
                ->get();

            foreach ($cancelledRequests as $pendingRequest) {
                $pendingRequest->forceFill([
                    'status' => ServiceRequestStatus::Cancelled,
                    'handled_by' => $cancelledBy->getKey(),
                    'handled_at' => now(),
                    'notes' => 'Pesanan dibatalkan.',
                ])->save();
            }

            $lockedOrder->forceFill([
                'status' => OrderStatus::Cancelled,
                'closed_by' => $cancelledBy->getKey(),
                'closed_at' => now(),
            ])->save();

            $tableChanged = $lockedTable->status !== DiningTableStatus::Available || $lockedTable->isDirty('table_group_id');

            if ($tableChanged) {
                $lockedTable->status = DiningTableStatus::Available;
                $lockedTable->save();
            }

            return [
                'order' => $lockedOrder->fresh(),
                'table' => $lockedTable->fresh(),
                'previous_order_status' => $previousOrderStatus,
                'previous_table_status' => $previousTableStatus,
                'table_changed' => $tableChanged,
                'other_group_tables' => $otherGroupTables,
                'cancelled_requests' => $cancelledRequests,
            ];
        });

        if ($conflict !== null) {
            abort(Response::HTTP_CONFLICT, $conflict);
        }

        if ($result === null) {
            abort(Response::HTTP_INTERNAL_SERVER_ERROR, 'Pembatalan pesanan gagal diproses.');
        }

        /** @var Order $cancelledOrder */
        $cancelledOrder = $result['order'];

        $cancelProperties = [
            'previous_status' => $result['previous_order_status']->value,
            'total_amount' => $cancelledOrder->total_amount,
        ];

        if ($authorizer !== null) {
            $cancelProperties['authorized_by_id'] = $authorizer['authorizer_id'];
            $cancelProperties['authorized_by_name'] = $authorizer['authorizer_name'];
        }

        $activity = $this->activityLogger->recordOrderCancel($cancelledBy, $cancelledOrder, $reason, $cancelProperties);

        event(new OrderStatusChanged($cancelledOrder, $result['previous_order_status']));

        if ($result['table_changed']) {
            /** @var DiningTable $table */
            $table = $result['table'];
            event(new TableStatusChanged($table, $result['previous_table_status'], $cancelledOrder));
        }

        foreach ($result['other_group_tables'] as $item) {
            if ($item['previous'] !== DiningTableStatus::Available) {
                event(new TableStatusChanged($item['table'], $item['previous'], null));
            }
        }

        foreach ($result['cancelled_requests'] as $cancelledRequest) {
            event(new ServiceRequestUpdated($cancelledRequest, ServiceRequestStatus::Pending));
        }

        return [
            'order' => $cancelledOrder->load(['items', 'openedBy', 'closedBy', 'diningTable']),
            'activity_id' => (int) $activity->getKey(),
        ];
    }

    private function lockTableForOrder(Order $order): DiningTable
    {
        /** @var DiningTable $table */
        $table = DiningTable::query()
            ->whereKey($order->dining_table_id)
            ->lockForUpdate()
            ->firstOrFail();

        return $table;
    }
}

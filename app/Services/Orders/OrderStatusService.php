<?php

namespace App\Services\Orders;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TableGroupStatus;
use App\Events\OrderStatusChanged;
use App\Events\TableStatusChanged;
use App\Events\WaiterOrderReady;
use App\Models\DiningTable;
use App\Models\Order;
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

    public function transition(Order $order, OrderStatus $target): Order
    {
        $result = DB::transaction(function () use ($order, $target): array {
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

            if ($lockedOrder->status === $target) {
                return [
                    'order' => $lockedOrder,
                    'previous_order_status' => $lockedOrder->status,
                    'previous_table_status' => $lockedTable->status,
                    'changed' => false,
                    'table_changed' => false,
                ];
            }

            if (! $lockedOrder->status->canTransitionTo($target)) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Perpindahan status pesanan dari %s ke %s tidak sah.',
                    $lockedOrder->status->label(),
                    $target->label(),
                ));
            }

            $previousOrderStatus = $lockedOrder->status;
            $previousTableStatus = $lockedTable->status;
            $targetTableStatus = $lockedOrder->payment_status === PaymentStatus::Paid
                ? DiningTableStatus::Paid
                : match ($target) {
                    OrderStatus::Preparing => DiningTableStatus::Processing,
                    OrderStatus::Ready => DiningTableStatus::Ready,
                    default => DiningTableStatus::Payment,
                };

            $lockedOrder->forceFill(['status' => $target])->save();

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

            if ($target === OrderStatus::Ready) {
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

    /**
     * @return array{order: Order, activity_id: int}
     */
    public function cancel(Order $order, User $cancelledBy, string $reason): array
    {
        $conflict = null;

        /** @var array{order: Order, table: DiningTable, previous_order_status: OrderStatus, previous_table_status: DiningTableStatus, table_changed: bool, other_group_tables: list<array{table: DiningTable, previous: DiningTableStatus}>}|null $result */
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

            $conflict = $this->payments->cancelPendingForOrder($lockedOrder);

            if ($conflict !== null) {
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

        $activity = $this->activityLogger->recordOrderCancel($cancelledBy, $cancelledOrder, $reason, [
            'previous_status' => $result['previous_order_status']->value,
            'total_amount' => $cancelledOrder->total_amount,
        ]);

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

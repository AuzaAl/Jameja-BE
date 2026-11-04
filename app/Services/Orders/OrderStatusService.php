<?php

namespace App\Services\Orders;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\User;
use App\Services\Audit\SensitiveActionLogger;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengatur status operasional order dan pembatalan ([08.7]-[08.9]).
 */
final class OrderStatusService
{
    public function __construct(
        private readonly SensitiveActionLogger $activityLogger,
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
            $targetTableStatus = match ($target) {
                OrderStatus::Preparing => DiningTableStatus::Processing,
                OrderStatus::Ready => DiningTableStatus::Ready,
                default => DiningTableStatus::Payment,
            };

            $lockedOrder->forceFill(['status' => $target])->save();

            $tableChanged = $lockedTable->status !== $targetTableStatus;

            if ($tableChanged) {
                $lockedTable->update(['status' => $targetTableStatus]);
            }

            return [
                'order' => $lockedOrder->fresh(),
                'table' => $lockedTable->fresh(),
                'previous_order_status' => $previousOrderStatus,
                'previous_table_status' => $previousTableStatus,
                'changed' => true,
                'table_changed' => $tableChanged,
            ];
        });

        /** @var Order $updatedOrder */
        $updatedOrder = $result['order'];

        if ($result['changed']) {
            event(new OrderStatusChanged($updatedOrder, $result['previous_order_status']));
        }

        if ($result['table_changed']) {
            /** @var DiningTable $table */
            $table = $result['table'];
            event(new TableStatusChanged($table, $result['previous_table_status'], $updatedOrder));
        }

        return $updatedOrder->load(['items', 'openedBy', 'diningTable']);
    }

    /**
     * @return array{order: Order, activity_id: int}
     */
    public function cancel(Order $order, User $cancelledBy, string $reason): array
    {
        $result = DB::transaction(function () use ($order, $cancelledBy): array {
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

            $previousOrderStatus = $lockedOrder->status;
            $previousTableStatus = $lockedTable->status;

            $lockedOrder->forceFill([
                'status' => OrderStatus::Cancelled,
                'closed_by' => $cancelledBy->getKey(),
                'closed_at' => now(),
            ])->save();

            $tableChanged = $lockedTable->status !== DiningTableStatus::Available;

            if ($tableChanged) {
                $lockedTable->update(['status' => DiningTableStatus::Available]);
            }

            return [
                'order' => $lockedOrder->fresh(),
                'table' => $lockedTable->fresh(),
                'previous_order_status' => $previousOrderStatus,
                'previous_table_status' => $previousTableStatus,
                'table_changed' => $tableChanged,
            ];
        });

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

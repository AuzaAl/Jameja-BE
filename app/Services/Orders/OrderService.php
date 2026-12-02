<?php

namespace App\Services\Orders;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderStatusChanged;
use App\Events\OrderSubmitted;
use App\Events\StationOrderTicket;
use App\Events\TableStatusChanged;
use App\Jobs\PrintStationTicket;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Support\OrderCode;
use App\Support\OrderSource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membuat order dan menambahkan item ke bill yang sama ([08.1]-[08.4]).
 */
final class OrderService
{
    /**
     * @param  array<int, array{menu_id: int, quantity: int, notes?: string|null}>  $items
     */
    public function create(
        DiningTable $table,
        ?User $openedBy,
        string $openedVia,
        array $items,
        ?string $notes = null,
    ): Order {
        $result = DB::transaction(function () use ($table, $openedBy, $openedVia, $items, $notes): array {
            $lockedTable = $this->lockTable($table);

            if (! $lockedTable->is_active) {
                abort(Response::HTTP_CONFLICT, 'Meja sedang tidak aktif.');
            }

            if ($lockedTable->activeOrder()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Meja masih memiliki sesi aktif. Gunakan endpoint tambah item.');
            }

            if ($lockedTable->table_group_id !== null
                && Order::query()
                    ->where('table_group_id', $lockedTable->table_group_id)
                    ->whereIn('status', OrderStatus::activeValues())
                    ->exists()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja ini sudah memiliki sesi aktif. Gunakan sesi grup tersebut.');
            }

            if ($lockedTable->status !== DiningTableStatus::Available) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Meja tidak dapat dibuka karena berstatus %s.',
                    $lockedTable->status->label(),
                ));
            }

            $settings = OperationalSetting::forOutlet((int) $lockedTable->outlet_id);

            $order = Order::query()->create([
                'outlet_id' => $lockedTable->outlet_id,
                'dining_table_id' => $lockedTable->getKey(),
                'table_group_id' => $lockedTable->table_group_id,
                'opened_by' => $openedBy?->getKey(),
                'opened_via' => $openedVia,
                'source' => OrderSource::resolve($openedBy, $openedVia),
                'code' => OrderCode::generate(),
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Unpaid,
                'subtotal' => 0,
                'discount_amount' => 0,
                ...$settings->snapshot(),
                'total_amount' => 0,
                'notes' => $notes,
            ]);

            $createdItems = $this->createItems($order, $items);
            $this->recalculate($order);

            $previousTableStatus = $lockedTable->status;
            $lockedTable->update(['status' => DiningTableStatus::Ordering]);

            $otherGroupTables = [];
            if ($lockedTable->table_group_id !== null) {
                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $lockedTable->table_group_id)
                    ->where('id', '!=', $lockedTable->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($otherTables as $otherTable) {
                    $otherPrev = $otherTable->status;
                    $otherTable->update(['status' => DiningTableStatus::Ordering]);
                    $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrev];
                }
            }

            return [
                'order' => $order,
                'items' => $createdItems,
                'previous_table_status' => $previousTableStatus,
                'other_group_tables' => $otherGroupTables,
            ];
        });

        $table->refresh();

        /** @var Order $order */
        $order = $result['order'];
        /** @var Collection<int, OrderItem> $createdItems */
        $createdItems = $result['items'];

        event(new TableStatusChanged($table, $result['previous_table_status'], $order));

        foreach ($result['other_group_tables'] as $item) {
            event(new TableStatusChanged($item['table'], $item['previous'], $order));
        }

        $this->dispatchOrderEvents($order, $createdItems);

        return $order->load(['items', 'openedBy', 'diningTable']);
    }

    /**
     * @param  array<int, array{menu_id: int, quantity: int, notes?: string|null}>  $items
     */
    public function addItems(Order $order, array $items): Order
    {
        $result = DB::transaction(function () use ($order, $items): array {
            $lockedTable = $this->lockTableForOrder($order);

            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedOrder->status->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan sudah tidak aktif dan tidak dapat ditambah item.');
            }

            if ($lockedOrder->payment_status->isSettled()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan sudah dibayar dan tidak dapat ditambah item.');
            }

            if ((int) $lockedOrder->paid_amount > 0) {
                abort(Response::HTTP_CONFLICT, 'Pesanan sudah menerima pembayaran sebagian dan tidak dapat ditambah item.');
            }

            if ($lockedOrder->payment_status === PaymentStatus::Pending
                || $lockedOrder->payments()->where('status', PaymentStatus::Pending->value)->exists()) {
                abort(Response::HTTP_CONFLICT, 'Pembayaran sedang diproses. Selesaikan atau tunggu pembayaran sebelum menambah item.');
            }

            if ($lockedOrder->billSplits()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan yang memiliki pembagian tagihan tidak dapat ditambah item. Hapus split bill terlebih dahulu.');
            }

            $createdItems = $this->createItems($lockedOrder, $items);
            $this->recalculate($lockedOrder);

            $previousOrderStatus = $lockedOrder->status;
            $previousTableStatus = $lockedTable->status;
            $orderStatusChanged = false;
            $tableStatusChanged = false;

            if (in_array($lockedOrder->status, [OrderStatus::Ready, OrderStatus::Served], true)) {
                $lockedOrder->forceFill(['status' => OrderStatus::New])->save();
                $orderStatusChanged = true;
            }

            if ($lockedOrder->status === OrderStatus::New
                && in_array($lockedTable->status, [
                    DiningTableStatus::Occupied,
                    DiningTableStatus::Processing,
                    DiningTableStatus::Ready,
                    DiningTableStatus::Payment,
                ], true)) {
                $tableStatusChanged = true;
                $lockedTable->update(['status' => DiningTableStatus::Ordering]);
            }

            $otherGroupTables = [];
            if ($lockedOrder->table_group_id !== null) {
                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $lockedOrder->table_group_id)
                    ->where('id', '!=', $lockedTable->id)
                    ->lockForUpdate()
                    ->get();

                $targetStatus = $lockedTable->status;

                foreach ($otherTables as $otherTable) {
                    $otherPrev = $otherTable->status;

                    if ($otherPrev !== $targetStatus) {
                        $otherTable->update(['status' => $targetStatus]);
                        $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrev];
                    }
                }
            }

            return [
                'order' => $lockedOrder->fresh(),
                'table' => $lockedTable->fresh(),
                'items' => $createdItems,
                'previous_order_status' => $previousOrderStatus,
                'previous_table_status' => $previousTableStatus,
                'order_status_changed' => $orderStatusChanged,
                'table_status_changed' => $tableStatusChanged,
                'other_group_tables' => $otherGroupTables,
            ];
        });

        /** @var DiningTable $table */
        $table = $result['table'];
        /** @var Order $updatedOrder */
        $updatedOrder = $result['order'];
        /** @var Collection<int, OrderItem> $createdItems */
        $createdItems = $result['items'];

        if ($result['order_status_changed']) {
            event(new OrderStatusChanged($updatedOrder, $result['previous_order_status']));
        }

        if ($result['table_status_changed']) {
            event(new TableStatusChanged($table, $result['previous_table_status'], $updatedOrder));
        }

        foreach ($result['other_group_tables'] as $item) {
            event(new TableStatusChanged($item['table'], $item['previous'], $updatedOrder));
        }

        $this->dispatchOrderEvents($updatedOrder, $createdItems);

        return $updatedOrder->load(['items', 'openedBy', 'diningTable']);
    }

    /**
     * @param  array<int, array{menu_id: int, quantity: int, notes?: string|null}>  $items
     * @return Collection<int, OrderItem>
     */
    private function createItems(Order $order, array $items): Collection
    {
        $menuIds = collect($items)
            ->pluck('menu_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        /** @var Collection<int, Menu> $menus */
        $menus = Menu::query()
            ->whereIn('id', $menuIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $errors = [];

        foreach ($items as $index => $item) {
            $menu = $menus->get((int) $item['menu_id']);

            if ($menu === null) {
                $errors["items.{$index}.menu_id"] = 'Menu tidak ditemukan.';

                continue;
            }

            if (! $menu->is_available) {
                $errors["items.{$index}.menu_id"] = sprintf(
                    'Menu "%s" sedang habis (sold out).',
                    $menu->name,
                );
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var Collection<int, OrderItem> $created */
        $created = collect();

        foreach ($items as $item) {
            /** @var Menu $menu */
            $menu = $menus->get((int) $item['menu_id']);
            $quantity = (int) $item['quantity'];
            $lineTotal = $menu->price * $quantity;

            $created->push(OrderItem::query()->create([
                'order_id' => $order->getKey(),
                'menu_id' => $menu->getKey(),
                'menu_name' => $menu->name,
                'unit_price' => $menu->price,
                'quantity' => $quantity,
                'line_total' => $lineTotal,
                'station' => $menu->station,
                'notes' => $item['notes'] ?? null,
            ]));
        }

        return $created;
    }

    private function recalculate(Order $order): void
    {
        $order->subtotal = (int) $order->items()->whereNull('voided_at')->sum('line_total');
        $order->recalculate();
        $order->save();
    }

    /**
     * @param  Collection<int, OrderItem>  $createdItems
     */
    private function dispatchOrderEvents(Order $order, Collection $createdItems): void
    {
        $order->loadMissing(['items', 'openedBy', 'diningTable']);

        event(new OrderSubmitted($order, $createdItems->pluck('id')->all()));

        $createdItems
            ->groupBy(fn (OrderItem $item): string => $item->station->value)
            ->each(function (Collection $stationItems) use ($order): void {
                /** @var OrderItem $firstItem */
                $firstItem = $stationItems->first();

                $itemIds = $stationItems->pluck('id')->all();

                event(new StationOrderTicket(
                    $order,
                    $firstItem->station,
                    $itemIds,
                ));

                if ((bool) config('printing.enabled', false)) {
                    PrintStationTicket::dispatch(
                        $order->getKey(),
                        $firstItem->station->value,
                        $itemIds,
                    );
                }
            });
    }

    private function lockTable(DiningTable $table): DiningTable
    {
        /** @var DiningTable $locked */
        $locked = DiningTable::query()
            ->whereKey($table->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        return $locked;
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

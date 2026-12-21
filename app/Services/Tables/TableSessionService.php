<?php

namespace App\Services\Tables;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceRequestStatus;
use App\Enums\ServiceRequestType;
use App\Enums\TableGroupStatus;
use App\Events\ServiceRequestUpdated;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\ServiceRequest;
use App\Models\TableGroup;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Support\OrderCode;
use App\Support\OrderSource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengelola sesi meja: buka, tutup, dan perpindahan status ([07.1]-[07.4]).
 *
 * Sesi meja direpresentasikan oleh satu Order aktif per meja. Perubahan status
 * meja disiarkan ke channel realtime outlet setelah transaksi database commit.
 */
final class TableSessionService
{
    public function open(
        DiningTable $table,
        ?User $openedBy = null,
        string $openedVia = 'staff',
        ?string $notes = null,
    ): Order {
        $result = DB::transaction(function () use ($table, $openedBy, $openedVia, $notes): array {
            $locked = $this->lockTable($table);

            if (! $locked->is_active) {
                abort(Response::HTTP_CONFLICT, 'Meja sedang tidak aktif.');
            }

            if ($locked->activeOrder()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Meja masih memiliki sesi aktif.');
            }

            if ($locked->table_group_id !== null
                && Order::query()
                    ->where('table_group_id', $locked->table_group_id)
                    ->whereIn('status', OrderStatus::activeValues())
                    ->exists()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja ini sudah memiliki sesi aktif. Gunakan sesi grup tersebut.');
            }

            if ($locked->status !== DiningTableStatus::Available) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Meja tidak dapat dibuka karena berstatus %s.',
                    $locked->status->label(),
                ));
            }

            $settings = OperationalSetting::forOutlet((int) $locked->outlet_id);

            $order = Order::query()->create([
                'outlet_id' => $locked->outlet_id,
                'dining_table_id' => $locked->getKey(),
                'table_group_id' => $locked->table_group_id,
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

            $previous = $locked->status;
            $locked->update(['status' => DiningTableStatus::Occupied]);

            $otherGroupTables = [];
            if ($locked->table_group_id !== null) {
                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $locked->table_group_id)
                    ->where('id', '!=', $locked->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($otherTables as $otherTable) {
                    $otherPrev = $otherTable->status;
                    $otherTable->update(['status' => DiningTableStatus::Occupied]);
                    $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrev];
                }
            }

            return [
                'order' => $order,
                'previous' => $previous,
                'other_group_tables' => $otherGroupTables,
            ];
        });

        $table->refresh();

        event(new TableStatusChanged($table, $result['previous'], $result['order']));

        foreach ($result['other_group_tables'] as $item) {
            event(new TableStatusChanged($item['table'], $item['previous'], $result['order']));
        }

        return $result['order']->load(['openedBy']);
    }

    public function close(DiningTable $table, ?User $closedBy = null, bool $requirePaidTable = false): ?Order
    {
        $result = DB::transaction(function () use ($table, $closedBy, $requirePaidTable): array {
            $locked = $this->lockTable($table);

            if ($requirePaidTable && $locked->status !== DiningTableStatus::Paid) {
                abort(Response::HTTP_FORBIDDEN, 'Meja belum berstatus lunas untuk ditutup oleh waiter.');
            }

            /** @var Order|null $session */
            $session = $locked->activeOrder()->lockForUpdate()->first();

            if ($session !== null && ($session->payment_status !== PaymentStatus::Paid || $session->remainingAmount() > 0)) {
                abort(Response::HTTP_CONFLICT, 'Pembayaran sesi meja belum lunas.');
            }

            if ($session !== null) {
                $session->forceFill([
                    'status' => OrderStatus::Paid,
                    'closed_by' => $closedBy?->getKey(),
                    'closed_at' => now(),
                ])->save();
            }

            $previous = $locked->status;
            $otherGroupTables = [];
            $groupId = $session->table_group_id ?? $locked->table_group_id;

            if ($groupId !== null) {
                $hasOtherActiveSession = Order::query()
                    ->where('table_group_id', $groupId)
                    ->whereIn('status', OrderStatus::activeValues())
                    ->when(
                        $session !== null,
                        fn ($query) => $query->where('id', '!=', $session->getKey()),
                    )
                    ->exists();

                if ($hasOtherActiveSession) {
                    abort(Response::HTTP_CONFLICT, 'Masih ada sesi aktif pada meja lain di grup ini. Tutup sesi tersebut terlebih dahulu.');
                }

                TableGroup::query()
                    ->whereKey($groupId)
                    ->lockForUpdate()
                    ->update([
                        'status' => TableGroupStatus::Closed,
                        'closed_at' => now(),
                    ]);

                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $groupId)
                    ->where('id', '!=', $locked->id)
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

                $locked->table_group_id = null;
            }

            $affectedTableIds = array_values(array_unique([
                (int) $locked->getKey(),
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
                    'handled_by' => $closedBy?->getKey(),
                    'handled_at' => now(),
                    'notes' => 'Sesi meja ditutup oleh kasir.',
                ])->save();
            }

            if ($locked->status !== DiningTableStatus::Available || $locked->isDirty('table_group_id')) {
                $locked->status = DiningTableStatus::Available;
                $locked->save();
            }

            return [
                'session' => $session,
                'previous' => $previous,
                'changed' => $previous !== DiningTableStatus::Available,
                'other_group_tables' => $otherGroupTables,
                'cancelled_requests' => $cancelledRequests,
            ];
        });

        $table->refresh();

        if ($result['changed']) {
            event(new TableStatusChanged($table, $result['previous'], $result['session']));
        }

        foreach ($result['other_group_tables'] as $item) {
            if ($item['previous'] !== DiningTableStatus::Available) {
                event(new TableStatusChanged($item['table'], $item['previous'], null));
            }
        }

        foreach ($result['cancelled_requests'] as $cancelledRequest) {
            event(new ServiceRequestUpdated($cancelledRequest, ServiceRequestStatus::Pending));
        }

        return $result['session']?->load(['openedBy', 'closedBy']);
    }

    /**
     * Pindahkan sesi aktif dari satu meja ke meja lain yang tersedia ([11.9]).
     */
    public function move(DiningTable $table, DiningTable $targetTable): Order
    {
        if ((int) $table->getKey() === (int) $targetTable->getKey()) {
            abort(Response::HTTP_CONFLICT, 'Meja asal dan meja tujuan tidak boleh sama.');
        }

        $result = DB::transaction(function () use ($table, $targetTable): array {
            $ids = collect([$table->getKey(), $targetTable->getKey()])
                ->sort()
                ->values();

            /** @var Collection<int, DiningTable> $tables */
            $tables = DiningTable::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var DiningTable $lockedSource */
            $lockedSource = $tables->get($table->getKey());
            /** @var DiningTable $lockedTarget */
            $lockedTarget = $tables->get($targetTable->getKey());

            if ((int) $lockedSource->outlet_id !== (int) $lockedTarget->outlet_id) {
                abort(Response::HTTP_NOT_FOUND, 'Meja tujuan tidak ditemukan pada outlet aktif.');
            }

            if ($lockedSource->table_group_id !== null) {
                abort(Response::HTTP_CONFLICT, 'Meja yang tergabung dalam grup tidak dapat dipindahkan. Bubarkan grup meja terlebih dahulu.');
            }

            /** @var Order|null $session */
            $session = $lockedSource->activeOrder()->lockForUpdate()->first();

            if ($session === null) {
                abort(Response::HTTP_CONFLICT, 'Tidak ada sesi aktif pada meja yang akan dipindahkan.');
            }

            if ($session->table_group_id !== null) {
                abort(Response::HTTP_CONFLICT, 'Sesi grup tidak dapat dipindahkan dengan endpoint ini.');
            }

            if (! $lockedTarget->is_active) {
                abort(Response::HTTP_CONFLICT, 'Meja tujuan sedang tidak aktif.');
            }

            if ($lockedTarget->table_group_id !== null) {
                abort(Response::HTTP_CONFLICT, 'Meja tujuan sedang tergabung dalam grup meja.');
            }

            if ($lockedTarget->status !== DiningTableStatus::Available || $lockedTarget->activeOrder()->exists()) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Meja tujuan tidak dapat digunakan karena berstatus %s.',
                    $lockedTarget->status->label(),
                ));
            }

            $sourcePrevious = $lockedSource->status;
            $targetPrevious = $lockedTarget->status;

            $session->forceFill([
                'dining_table_id' => $lockedTarget->getKey(),
            ])->save();

            $lockedSource->update(['status' => DiningTableStatus::Available]);
            $lockedTarget->update(['status' => $sourcePrevious]);

            return [
                'session' => $session,
                'source_previous' => $sourcePrevious,
                'target_previous' => $targetPrevious,
            ];
        });

        $table->refresh();
        $targetTable->refresh();

        event(new TableStatusChanged($table, $result['source_previous'], $result['session']));
        event(new TableStatusChanged($targetTable, $result['target_previous'], $result['session']));

        return $result['session']->load(['openedBy', 'closedBy']);
    }

    /**
     * Sinkronkan status meja setelah pembayaran lunas/refund ([11.19]).
     *
     * Dipanggil setelah transaksi pembayaran commit agar urutan lock tetap
     * table -> order dan tidak deadlock dengan PaymentService.
     */
    public function syncPaymentStatus(Order $order): void
    {
        $result = DB::transaction(function () use ($order): array {
            /** @var Order|null $snapshot */
            $snapshot = Order::query()->find($order->getKey());

            if ($snapshot === null || ! $snapshot->status->isActive()) {
                return ['tables' => [], 'session' => null];
            }

            /** @var Collection<int, DiningTable> $tables */
            $tables = DiningTable::query()
                ->where(function ($query) use ($snapshot): void {
                    $query->whereKey($snapshot->dining_table_id);

                    if ($snapshot->table_group_id !== null) {
                        $query->orWhere('table_group_id', $snapshot->table_group_id);
                    }
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedOrder === null || ! $lockedOrder->status->isActive()) {
                return ['tables' => [], 'session' => null];
            }

            $target = match ($lockedOrder->payment_status) {
                PaymentStatus::Paid => DiningTableStatus::Paid,
                PaymentStatus::PartiallyPaid, PaymentStatus::Refunded => DiningTableStatus::Payment,
                default => null,
            };

            if ($target === null) {
                return ['tables' => [], 'session' => $lockedOrder];
            }

            $changedTables = [];

            foreach ($tables as $table) {
                if ($target === DiningTableStatus::Payment && $table->status !== DiningTableStatus::Paid) {
                    continue;
                }

                if ($table->status === $target) {
                    continue;
                }

                $previous = $table->status;
                $table->update(['status' => $target]);
                $changedTables[] = ['table' => $table, 'previous' => $previous];
            }

            $completedBillRequests = new Collection;

            if ($lockedOrder->payment_status === PaymentStatus::Paid && $lockedOrder->remainingAmount() === 0) {
                $affectedTableIds = $tables->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

                /** @var Collection<int, ServiceRequest> $completedBillRequests */
                $completedBillRequests = ServiceRequest::query()
                    ->where('type', ServiceRequestType::RequestBill->value)
                    ->where('status', ServiceRequestStatus::Pending->value)
                    ->where(function ($query) use ($lockedOrder, $affectedTableIds): void {
                        $query->where('order_id', $lockedOrder->getKey());

                        if ($affectedTableIds !== []) {
                            $query->orWhereIn('dining_table_id', $affectedTableIds);
                        }
                    })
                    ->lockForUpdate()
                    ->get();

                foreach ($completedBillRequests as $billRequest) {
                    $billRequest->forceFill([
                        'status' => ServiceRequestStatus::Completed,
                        'handled_at' => now(),
                        'resolution_notes' => 'Otomatis selesai setelah pembayaran lunas.',
                    ])->save();
                }
            }

            return [
                'tables' => $changedTables,
                'session' => $lockedOrder,
                'completed_bill_requests' => $completedBillRequests,
            ];
        });

        foreach ($result['tables'] as $item) {
            event(new TableStatusChanged($item['table'], $item['previous'], $result['session']));
        }

        foreach ($result['completed_bill_requests'] ?? [] as $billRequest) {
            event(new ServiceRequestUpdated($billRequest->fresh(['diningTable', 'order', 'handledBy']) ?? $billRequest, ServiceRequestStatus::Pending));
        }
    }

    /**
     * Tutup paksa sesi meja yang nyangkut ([11.20]).
     *
     * Sesi lunas ditutup normal. Sesi yang belum lunas dibatalkan tanpa
     * menghapus record pembayaran; payment pending ditandai gagal.
     *
     * @return array{
     *     session: Order|null,
     *     previous: DiningTableStatus,
     *     previous_session_status: OrderStatus|null,
     *     outcome: string,
     *     changed: bool,
     *     pending_payments_failed: int,
     *     other_group_tables: array<int, array{table: DiningTable, previous: DiningTableStatus}>,
     *     cancelled_requests: Collection<int, ServiceRequest>
     * }
     */
    public function forceClose(DiningTable $table, User $closedBy, string $reason): array
    {
        /** @var Order|null $activeSession */
        $activeSession = $table->activeOrder()->first();
        $pendingPaymentsCancelled = 0;

        if ($activeSession !== null && $activeSession->payment_status !== PaymentStatus::Paid) {
            $pendingPaymentsCancelled = $activeSession->payments()
                ->where('status', PaymentStatus::Pending->value)
                ->count();

            if ($pendingPaymentsCancelled > 0) {
                $conflict = app(PaymentService::class)
                    ->cancelPendingForOrder($activeSession);

                if ($conflict !== null) {
                    abort(Response::HTTP_CONFLICT, $conflict);
                }
            }
        }

        $result = DB::transaction(function () use ($table, $closedBy, $reason, $pendingPaymentsCancelled): array {
            $locked = $this->lockTable($table);

            /** @var Order|null $session */
            $session = $locked->activeOrder()->lockForUpdate()->first();

            $previous = $locked->status;
            $previousSessionStatus = $session?->status;
            $pendingPaymentsFailed = 0;

            if ($session !== null && $session->payment_status === PaymentStatus::Paid) {
                $outcome = 'closed';
                $session->forceFill([
                    'status' => OrderStatus::Paid,
                    'closed_by' => $closedBy->getKey(),
                    'closed_at' => now(),
                    'notes' => $this->appendForceCloseNote($session->notes, $reason),
                ])->save();
            } elseif ($session !== null) {
                $outcome = 'cancelled';

                if ($session->payments()
                    ->where('status', PaymentStatus::Pending->value)
                    ->exists()) {
                    abort(Response::HTTP_CONFLICT, 'Pembayaran QRIS baru sedang diproses. Ulangi tutup paksa.');
                }

                $pendingPaymentsFailed = $pendingPaymentsCancelled;

                $session->forceFill([
                    'status' => OrderStatus::Cancelled,
                    'closed_by' => $closedBy->getKey(),
                    'closed_at' => now(),
                    'notes' => $this->appendForceCloseNote($session->notes, $reason),
                ])->save();
            } else {
                $outcome = $previous === DiningTableStatus::Available ? 'no_session' : 'released';
            }

            $groupId = $session->table_group_id ?? $locked->table_group_id;
            $otherGroupTables = [];

            if ($groupId !== null) {
                TableGroup::query()
                    ->whereKey($groupId)
                    ->lockForUpdate()
                    ->update([
                        'status' => TableGroupStatus::Closed,
                        'closed_at' => now(),
                    ]);

                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $groupId)
                    ->where('id', '!=', $locked->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($otherTables as $otherTable) {
                    $otherPrevious = $otherTable->status;
                    $otherTable->update([
                        'table_group_id' => null,
                        'status' => DiningTableStatus::Available,
                    ]);
                    $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrevious];
                }

                $locked->table_group_id = null;
            }

            $changed = $locked->status !== DiningTableStatus::Available
                || $locked->isDirty('table_group_id');

            if ($changed) {
                $locked->status = DiningTableStatus::Available;
                $locked->save();
            }

            $affectedTableIds = array_values(array_unique([
                (int) $locked->getKey(),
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
                    'handled_by' => $closedBy->getKey(),
                    'handled_at' => now(),
                    'resolution_notes' => $reason,
                ])->save();
            }

            return [
                'session' => $session,
                'previous' => $previous,
                'previous_session_status' => $previousSessionStatus,
                'outcome' => $outcome,
                'changed' => $changed,
                'pending_payments_failed' => $pendingPaymentsFailed,
                'other_group_tables' => $otherGroupTables,
                'cancelled_requests' => $cancelledRequests,
            ];
        });

        $table->refresh();

        if ($result['changed']) {
            event(new TableStatusChanged($table, $result['previous'], $result['session']));
        }

        foreach ($result['other_group_tables'] as $item) {
            if ($item['previous'] !== DiningTableStatus::Available) {
                event(new TableStatusChanged($item['table'], $item['previous'], null));
            }
        }

        foreach ($result['cancelled_requests'] as $cancelledRequest) {
            event(new ServiceRequestUpdated($cancelledRequest->fresh(['diningTable', 'order', 'handledBy']) ?? $cancelledRequest, ServiceRequestStatus::Pending));
        }

        return $result;
    }

    public function transition(DiningTable $table, DiningTableStatus $target): DiningTable
    {
        $result = DB::transaction(function () use ($table, $target): array {
            $locked = $this->lockTable($table);
            $previous = $locked->status;

            if (in_array($target, [DiningTableStatus::Available, DiningTableStatus::Occupied, DiningTableStatus::Paid], true)) {
                abort(Response::HTTP_CONFLICT, 'Gunakan endpoint buka, tutup, atau pembayaran untuk status tersebut.');
            }

            if ($previous === $target) {
                return ['previous' => $previous, 'changed' => false, 'session' => null];
            }

            if (! $previous->canTransitionTo($target)) {
                abort(Response::HTTP_CONFLICT, sprintf(
                    'Perpindahan status meja dari %s ke %s tidak sah.',
                    $previous->label(),
                    $target->label(),
                ));
            }

            if (! $locked->activeOrder()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Tidak ada sesi aktif pada meja ini.');
            }

            $locked->update(['status' => $target]);

            $otherGroupTables = [];
            if ($locked->table_group_id !== null) {
                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $locked->table_group_id)
                    ->where('id', '!=', $locked->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($otherTables as $otherTable) {
                    $otherPrev = $otherTable->status;
                    if ($otherPrev !== $target) {
                        $otherTable->update(['status' => $target]);
                        $otherGroupTables[] = ['table' => $otherTable, 'previous' => $otherPrev];
                    }
                }
            }

            /** @var Order|null $session */
            $session = $locked->activeOrder()->first();

            return [
                'previous' => $previous,
                'changed' => true,
                'session' => $session,
                'other_group_tables' => $otherGroupTables,
            ];
        });

        $table->refresh();

        if ($result['changed']) {
            event(new TableStatusChanged($table, $result['previous'], $result['session']));
        }

        foreach ($result['other_group_tables'] ?? [] as $item) {
            event(new TableStatusChanged($item['table'], $item['previous'], $result['session']));
        }

        return $table;
    }

    private function appendForceCloseNote(?string $notes, string $reason): string
    {
        $entry = sprintf('[Force close %s] %s', now()->toIso8601String(), trim($reason));

        return $notes === null || trim($notes) === ''
            ? $entry
            : $notes."\n".$entry;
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
}

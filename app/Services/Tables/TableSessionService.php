<?php

namespace App\Services\Tables;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TableGroupStatus;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\TableGroup;
use App\Models\User;
use App\Support\OrderCode;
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

    public function close(DiningTable $table, ?User $closedBy = null): ?Order
    {
        $result = DB::transaction(function () use ($table, $closedBy): array {
            $locked = $this->lockTable($table);

            /** @var Order|null $session */
            $session = $locked->activeOrder()->lockForUpdate()->first();

            if ($session !== null && $session->payment_status !== PaymentStatus::Paid) {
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

            if ($session !== null && $session->table_group_id !== null) {
                TableGroup::query()
                    ->whereKey($session->table_group_id)
                    ->lockForUpdate()
                    ->update([
                        'status' => TableGroupStatus::Closed,
                        'closed_at' => now(),
                    ]);

                /** @var Collection<int, DiningTable> $otherTables */
                $otherTables = DiningTable::query()
                    ->where('table_group_id', $session->table_group_id)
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

            if ($locked->status !== DiningTableStatus::Available || $locked->isDirty('table_group_id')) {
                $locked->status = DiningTableStatus::Available;
                $locked->save();
            }

            return [
                'session' => $session,
                'previous' => $previous,
                'changed' => $previous !== DiningTableStatus::Available,
                'other_group_tables' => $otherGroupTables,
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

    public function transition(DiningTable $table, DiningTableStatus $target): DiningTable
    {
        $result = DB::transaction(function () use ($table, $target): array {
            $locked = $this->lockTable($table);
            $previous = $locked->status;

            if (in_array($target, [DiningTableStatus::Available, DiningTableStatus::Occupied], true)) {
                abort(Response::HTTP_CONFLICT, 'Gunakan endpoint buka atau tutup meja untuk status tersebut.');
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

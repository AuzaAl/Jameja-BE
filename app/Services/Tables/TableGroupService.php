<?php

namespace App\Services\Tables;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\TableGroupStatus;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\TableGroup;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengelola penggabungan beberapa meja menjadi satu tagihan/sesi ([11.10]).
 */
final class TableGroupService
{
    /**
     * Buat grup meja baru dari 2 meja atau lebih ([11.10]).
     *
     * @param  array<int, int>  $tableIds
     */
    public function create(
        Outlet $outlet,
        array $tableIds,
        ?string $name = null,
        ?User $user = null,
    ): TableGroup {
        $uniqueIds = collect($tableIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($uniqueIds->count() < 2) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Penggabungan meja memerlukan setidaknya 2 meja.');
        }

        /** @var array<int, TableStatusChanged> $events */
        $events = [];

        /** @var TableGroup $group */
        $group = DB::transaction(function () use ($outlet, $uniqueIds, $name, &$events): TableGroup {
            /** @var Collection<int, DiningTable> $tables */
            $tables = DiningTable::query()
                ->whereIn('id', $uniqueIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($tables->count() !== $uniqueIds->count()) {
                abort(Response::HTTP_NOT_FOUND, 'Beberapa meja tidak ditemukan.');
            }

            foreach ($tables as $table) {
                if ((int) $table->outlet_id !== (int) $outlet->getKey()) {
                    abort(Response::HTTP_NOT_FOUND, sprintf('Meja %s tidak ditemukan pada outlet aktif.', $table->code));
                }

                if (! $table->is_active) {
                    abort(Response::HTTP_CONFLICT, sprintf('Meja %s sedang tidak aktif.', $table->code));
                }

                if ($table->table_group_id !== null) {
                    abort(Response::HTTP_CONFLICT, sprintf('Meja %s sudah tergabung dalam grup lain.', $table->code));
                }
            }

            /** @var Collection<int, Order> $activeOrders */
            $activeOrders = Order::query()
                ->whereIn('dining_table_id', $uniqueIds)
                ->whereIn('status', OrderStatus::activeValues())
                ->lockForUpdate()
                ->get();

            if ($activeOrders->count() > 1) {
                abort(Response::HTTP_CONFLICT, 'Hanya boleh ada satu meja dengan sesi aktif saat penggabungan meja.');
            }

            /** @var Order|null $existingSession */
            $existingSession = $activeOrders->first();

            foreach ($tables as $table) {
                if ($existingSession !== null && (int) $table->getKey() === (int) $existingSession->dining_table_id) {
                    continue;
                }

                if ($table->status !== DiningTableStatus::Available) {
                    abort(Response::HTTP_CONFLICT, sprintf(
                        'Meja %s tidak dapat digabung karena berstatus %s.',
                        $table->code,
                        $table->status->label(),
                    ));
                }
            }

            /** @var TableGroup $createdGroup */
            $createdGroup = TableGroup::query()->create([
                'outlet_id' => $outlet->getKey(),
                'name' => $name,
                'status' => TableGroupStatus::Active,
                'opened_at' => now(),
            ]);

            DiningTable::query()
                ->whereIn('id', $uniqueIds)
                ->update(['table_group_id' => $createdGroup->getKey()]);

            if ($existingSession !== null) {
                $existingSession->forceFill(['table_group_id' => $createdGroup->getKey()])->save();

                /** @var DiningTable $primaryTable */
                $primaryTable = $tables->firstWhere('id', $existingSession->dining_table_id);
                $targetStatus = $primaryTable->status;

                foreach ($tables as $table) {
                    if ((int) $table->getKey() === (int) $primaryTable->getKey() || $table->status === $targetStatus) {
                        continue;
                    }

                    $previous = $table->status;
                    $table->update(['status' => $targetStatus]);
                    $events[] = new TableStatusChanged($table->fresh(), $previous, $existingSession);
                }
            }

            return $createdGroup;
        });

        $this->dispatchEvents($events);

        return $group->fresh(['tables.area', 'activeOrder.openedBy']);
    }

    /**
     * Tambahkan satu meja tersedia ke grup aktif ([11.10]).
     */
    public function addTable(TableGroup $group, DiningTable $table): TableGroup
    {
        /** @var array<int, TableStatusChanged> $events */
        $events = [];

        DB::transaction(function () use ($group, $table, &$events): void {
            /** @var TableGroup $lockedGroup */
            $lockedGroup = TableGroup::query()
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedGroup->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja sudah tidak aktif.');
            }

            /** @var DiningTable $lockedTable */
            $lockedTable = DiningTable::query()
                ->whereKey($table->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedTable->outlet_id !== (int) $lockedGroup->outlet_id) {
                abort(Response::HTTP_NOT_FOUND, sprintf('Meja %s tidak ditemukan pada outlet aktif.', $lockedTable->code));
            }

            if (! $lockedTable->is_active) {
                abort(Response::HTTP_CONFLICT, sprintf('Meja %s sedang tidak aktif.', $lockedTable->code));
            }

            if ($lockedTable->table_group_id !== null) {
                abort(Response::HTTP_CONFLICT, sprintf('Meja %s sudah tergabung dalam grup.', $lockedTable->code));
            }

            if ($lockedTable->activeOrder()->exists()) {
                abort(Response::HTTP_CONFLICT, sprintf('Meja %s masih memiliki sesi aktif terpisah.', $lockedTable->code));
            }

            /** @var Order|null $activeSession */
            $activeSession = $lockedGroup->activeOrder()->lockForUpdate()->first();

            $parentStatus = $activeSession !== null
                ? DiningTable::query()->findOrFail($activeSession->dining_table_id)->status
                : $lockedTable->status;

            $previous = $lockedTable->status;

            $lockedTable->update([
                'table_group_id' => $lockedGroup->getKey(),
                'status' => $parentStatus,
            ]);

            if ($previous !== $parentStatus) {
                $events[] = new TableStatusChanged($lockedTable->fresh(), $previous, $activeSession);
            }
        });

        $this->dispatchEvents($events);

        return $group->fresh(['tables.area', 'activeOrder.openedBy']);
    }

    /**
     * Lepaskan meja dari grup ([11.10]).
     */
    public function removeTable(TableGroup $group, DiningTable $table): TableGroup
    {
        /** @var array<int, TableStatusChanged> $events */
        $events = [];

        DB::transaction(function () use ($group, $table, &$events): void {
            /** @var TableGroup $lockedGroup */
            $lockedGroup = TableGroup::query()
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedGroup->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja sudah tidak aktif.');
            }

            /** @var DiningTable $lockedTable */
            $lockedTable = DiningTable::query()
                ->whereKey($table->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedTable->table_group_id !== (int) $lockedGroup->getKey()) {
                abort(Response::HTTP_CONFLICT, 'Meja tidak terdaftar dalam grup ini.');
            }

            /** @var Order|null $activeSession */
            $activeSession = $lockedGroup->activeOrder()->lockForUpdate()->first();

            if ($activeSession !== null && (int) $activeSession->dining_table_id === (int) $lockedTable->getKey()) {
                abort(Response::HTTP_CONFLICT, 'Meja utama yang memiliki pesanan aktif tidak dapat dilepaskan dari grup. Pindahkan pesanan lebih dahulu.');
            }

            $previous = $lockedTable->status;
            $lockedTable->update([
                'table_group_id' => null,
                'status' => DiningTableStatus::Available,
            ]);

            if ($previous !== DiningTableStatus::Available) {
                $events[] = new TableStatusChanged($lockedTable->fresh(), $previous, null);
            }

            /** @var Collection<int, DiningTable> $remainingTables */
            $remainingTables = DiningTable::query()
                ->where('table_group_id', $lockedGroup->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($remainingTables->count() < 2) {
                $this->closeRemainingMembers($remainingTables, $activeSession, $events);

                $lockedGroup->update([
                    'status' => TableGroupStatus::Closed,
                    'closed_at' => now(),
                ]);
            }
        });

        $this->dispatchEvents($events);

        return $group->fresh(['tables.area', 'activeOrder.openedBy']);
    }

    /**
     * Bubarkan grup meja; sesi aktif (jika ada) tetap berjalan di meja utamanya ([11.10]).
     */
    public function dissolve(TableGroup $group, ?User $user = null): void
    {
        /** @var array<int, TableStatusChanged> $events */
        $events = [];

        DB::transaction(function () use ($group, &$events): void {
            /** @var TableGroup $lockedGroup */
            $lockedGroup = TableGroup::query()
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Order|null $activeSession */
            $activeSession = $lockedGroup->activeOrder()->lockForUpdate()->first();

            /** @var Collection<int, DiningTable> $tables */
            $tables = DiningTable::query()
                ->where('table_group_id', $lockedGroup->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $this->closeRemainingMembers($tables, $activeSession, $events);

            $lockedGroup->update([
                'status' => TableGroupStatus::Closed,
                'closed_at' => now(),
            ]);
        });

        $this->dispatchEvents($events);
    }

    /**
     * Lepaskan semua meja anggota dari grup. Meja utama sesi aktif tetap
     * mempertahankan statusnya agar pesanan tidak kehilangan konteks meja.
     *
     * @param  Collection<int, DiningTable>  $tables
     * @param  array<int, TableStatusChanged>  $events
     */
    private function closeRemainingMembers(Collection $tables, ?Order $activeSession, array &$events): void
    {
        foreach ($tables as $table) {
            if ($activeSession !== null && (int) $table->getKey() === (int) $activeSession->dining_table_id) {
                $table->update(['table_group_id' => null]);

                continue;
            }

            $previous = $table->status;
            $table->update([
                'table_group_id' => null,
                'status' => DiningTableStatus::Available,
            ]);

            if ($previous !== DiningTableStatus::Available) {
                $events[] = new TableStatusChanged($table->fresh(), $previous, null);
            }
        }

        if ($activeSession !== null) {
            $activeSession->forceFill(['table_group_id' => null])->save();
        }
    }

    /**
     * @param  array<int, TableStatusChanged>  $events
     */
    private function dispatchEvents(array $events): void
    {
        foreach ($events as $event) {
            event($event);
        }
    }
}

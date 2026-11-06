<?php

namespace App\Services\Tables;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\TableGroupStatus;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\TableGroup;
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
    public function createGroup(
        int $outletId,
        array $tableIds,
        ?string $name = null,
    ): TableGroup {
        $uniqueIds = collect($tableIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($uniqueIds->count() < 2) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Penggabungan meja memerlukan setidaknya 2 meja.');
        }

        $eventsToDispatch = [];

        /** @var TableGroup $group */
        $group = DB::transaction(function () use ($outletId, $uniqueIds, $name, &$eventsToDispatch): TableGroup {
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
                if ((int) $table->outlet_id !== $outletId) {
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
                abort(Response::HTTP_CONFLICT, 'Hanya satu pesanan aktif yang dapat digabungkan. Selesaikan atau batalkan pesanan lainnya terlebih dahulu.');
            }

            /** @var Order|null $existingSession */
            $existingSession = $activeOrders->first();

            /** @var TableGroup $createdGroup */
            $createdGroup = TableGroup::query()->create([
                'outlet_id' => $outletId,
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
                    if ($table->id !== $primaryTable->id && $table->status !== $targetStatus) {
                        $prev = $table->status;
                        $table->update(['status' => $targetStatus]);
                        $eventsToDispatch[] = new TableStatusChanged($table->fresh(), $prev, $existingSession);
                    }
                }
            }

            return $createdGroup;
        });

        foreach ($eventsToDispatch as $event) {
            event($event);
        }

        return $group->load(['tables', 'activeOrder']);
    }

    /**
     * Tambahkan meja baru ke grup aktif yang sudah ada ([11.10]).
     *
     * @param  array<int, int>  $tableIds
     */
    public function addTables(TableGroup $group, array $tableIds): TableGroup
    {
        $uniqueIds = collect($tableIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($uniqueIds->isEmpty()) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Pilih setidaknya satu meja untuk ditambahkan.');
        }

        $eventsToDispatch = [];

        DB::transaction(function () use ($group, $uniqueIds, &$eventsToDispatch): void {
            /** @var TableGroup $lockedGroup */
            $lockedGroup = TableGroup::query()
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedGroup->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja sudah tidak aktif.');
            }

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
                if ((int) $table->outlet_id !== (int) $lockedGroup->outlet_id) {
                    abort(Response::HTTP_NOT_FOUND, sprintf('Meja %s tidak ditemukan pada outlet aktif.', $table->code));
                }

                if (! $table->is_active) {
                    abort(Response::HTTP_CONFLICT, sprintf('Meja %s sedang tidak aktif.', $table->code));
                }

                if ($table->table_group_id !== null) {
                    abort(Response::HTTP_CONFLICT, sprintf('Meja %s sudah tergabung dalam grup.', $table->code));
                }

                if ($table->activeOrder()->exists()) {
                    abort(Response::HTTP_CONFLICT, sprintf('Meja %s masih memiliki sesi aktif terpisah.', $table->code));
                }
            }

            /** @var Order|null $activeSession */
            $activeSession = $lockedGroup->activeOrder()->lockForUpdate()->first();

            DiningTable::query()
                ->whereIn('id', $uniqueIds)
                ->update(['table_group_id' => $lockedGroup->getKey()]);

            if ($activeSession !== null) {
                /** @var DiningTable $primaryTable */
                $primaryTable = DiningTable::query()->findOrFail($activeSession->dining_table_id);
                $targetStatus = $primaryTable->status;

                foreach ($tables as $table) {
                    if ($table->status !== $targetStatus) {
                        $prev = $table->status;
                        $table->update(['status' => $targetStatus]);
                        $eventsToDispatch[] = new TableStatusChanged($table->fresh(), $prev, $activeSession);
                    }
                }
            }
        });

        foreach ($eventsToDispatch as $event) {
            event($event);
        }

        return $group->fresh(['tables', 'activeOrder']);
    }

    /**
     * Lepaskan meja dari grup ([11.10]).
     */
    public function removeTable(TableGroup $group, DiningTable $table): TableGroup
    {
        $eventsToDispatch = [];

        DB::transaction(function () use ($group, $table, &$eventsToDispatch): void {
            /** @var TableGroup $lockedGroup */
            $lockedGroup = TableGroup::query()
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedGroup->isActive()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja sudah tidak aktif.');
            }

            if ((int) $table->table_group_id !== (int) $lockedGroup->id) {
                abort(Response::HTTP_CONFLICT, 'Meja tidak terdaftar dalam grup ini.');
            }

            /** @var Order|null $activeSession */
            $activeSession = $lockedGroup->activeOrder()->lockForUpdate()->first();

            if ($activeSession !== null && (int) $activeSession->dining_table_id === (int) $table->id) {
                abort(Response::HTTP_CONFLICT, 'Meja utama yang memiliki pesanan aktif tidak dapat dilepaskan dari grup. Pindahkan pesanan lebih dahulu.');
            }

            $prevStatus = $table->status;
            $table->update([
                'table_group_id' => null,
                'status' => DiningTableStatus::Available,
            ]);

            if ($prevStatus !== DiningTableStatus::Available) {
                $eventsToDispatch[] = new TableStatusChanged($table->fresh(), $prevStatus, null);
            }

            $remainingCount = DiningTable::query()->where('table_group_id', $lockedGroup->id)->count();

            if ($remainingCount < 2 && $activeSession === null) {
                // Dissolve single/empty remaining tables if no session exists
                DiningTable::query()
                    ->where('table_group_id', $lockedGroup->id)
                    ->get()
                    ->each(function (DiningTable $remTable) use (&$eventsToDispatch): void {
                        $p = $remTable->status;
                        $remTable->update([
                            'table_group_id' => null,
                            'status' => DiningTableStatus::Available,
                        ]);
                        if ($p !== DiningTableStatus::Available) {
                            $eventsToDispatch[] = new TableStatusChanged($remTable->fresh(), $p, null);
                        }
                    });

                $lockedGroup->update([
                    'status' => TableGroupStatus::Closed,
                    'closed_at' => now(),
                ]);
            }
        });

        foreach ($eventsToDispatch as $event) {
            event($event);
        }

        return $group->fresh(['tables', 'activeOrder']);
    }

    /**
     * Bubarkan grup meja (hanya bila tidak ada pesanan aktif) ([11.10]).
     */
    public function dissolveGroup(TableGroup $group): void
    {
        $eventsToDispatch = [];

        DB::transaction(function () use ($group, &$eventsToDispatch): void {
            /** @var TableGroup $lockedGroup */
            $lockedGroup = TableGroup::query()
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedGroup->activeOrder()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Grup meja memiliki pesanan aktif. Tutup atau batalkan pesanan terlebih dahulu.');
            }

            /** @var Collection<int, DiningTable> $tables */
            $tables = DiningTable::query()
                ->where('table_group_id', $lockedGroup->id)
                ->lockForUpdate()
                ->get();

            foreach ($tables as $table) {
                $prev = $table->status;
                $table->update([
                    'table_group_id' => null,
                    'status' => DiningTableStatus::Available,
                ]);

                if ($prev !== DiningTableStatus::Available) {
                    $eventsToDispatch[] = new TableStatusChanged($table->fresh(), $prev, null);
                }
            }

            $lockedGroup->update([
                'status' => TableGroupStatus::Closed,
                'closed_at' => now(),
            ]);
        });

        foreach ($eventsToDispatch as $event) {
            event($event);
        }
    }
}

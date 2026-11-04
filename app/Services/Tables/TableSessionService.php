<?php

namespace App\Services\Tables;

use App\Enums\DiningTableStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\TableStatusChanged;
use App\Models\DiningTable;
use App\Models\OperationalSetting;
use App\Models\Order;
use App\Models\User;
use App\Support\OrderCode;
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

            return ['order' => $order, 'previous' => $previous];
        });

        $table->refresh();

        event(new TableStatusChanged($table, $result['previous'], $result['order']));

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

            if ($locked->status !== DiningTableStatus::Available) {
                $locked->update(['status' => DiningTableStatus::Available]);
            }

            return [
                'session' => $session,
                'previous' => $previous,
                'changed' => $previous !== DiningTableStatus::Available,
            ];
        });

        $table->refresh();

        if ($result['changed']) {
            event(new TableStatusChanged($table, $result['previous'], $result['session']));
        }

        return $result['session']?->load(['openedBy', 'closedBy']);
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

            /** @var Order|null $session */
            $session = $locked->activeOrder()->first();

            return ['previous' => $previous, 'changed' => true, 'session' => $session];
        });

        $table->refresh();

        if ($result['changed']) {
            event(new TableStatusChanged($table, $result['previous'], $result['session']));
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

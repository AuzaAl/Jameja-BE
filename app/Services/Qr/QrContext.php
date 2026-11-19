<?php

namespace App\Services\Qr;

use App\Enums\OrderStatus;
use App\Models\DiningTable;
use App\Models\Order;

final class QrContext
{
    public function findTable(string $token): ?DiningTable
    {
        /** @var DiningTable|null $table */
        $table = DiningTable::query()
            ->where('qr_token', $token)
            ->with(['area', 'tableGroup'])
            ->first();

        return $table;
    }

    public function activeOrder(DiningTable $table): ?Order
    {
        /** @var Order|null $direct */
        $direct = $table->activeOrder()->first();

        if ($direct !== null || $table->table_group_id === null) {
            return $direct;
        }

        /** @var Order|null $groupOrder */
        $groupOrder = Order::query()
            ->where('table_group_id', $table->table_group_id)
            ->whereIn('status', OrderStatus::activeValues())
            ->latest('id')
            ->first();

        return $groupOrder;
    }
}

<?php

namespace App\Services\Orders;

use App\Enums\BillSplitType;
use App\Enums\PaymentStatus;
use App\Models\BillSplit;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membagi bill per item atau per orang ([11.6]).
 *
 * Nominal setiap split selalu dihitung di server dan dijamin berjumlah sama
 * dengan total order, termasuk diskon, service charge, pajak, dan pembulatan.
 */
final class BillSplitService
{
    /**
     * @param  array<int, array{label: string, items: array<int, array{order_item_id: int, quantity: int}>}>  $splits
     * @return Collection<int, BillSplit>
     */
    public function createByItem(Order $order, array $splits): Collection
    {
        /** @var Collection<int, BillSplit> $created */
        $created = DB::transaction(function () use ($order, $splits): Collection {
            $lockedOrder = $this->prepare($order);

            /** @var Collection<int, OrderItem> $orderItems */
            $orderItems = $lockedOrder->items()
                ->whereNull('voided_at')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($orderItems->isEmpty()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan belum memiliki item untuk dibagi.');
            }

            $allocatedQuantities = [];
            $weights = [];
            $normalized = [];

            foreach ($splits as $index => $split) {
                $baseAmount = 0;
                $splitItems = [];

                foreach ($split['items'] as $item) {
                    $orderItemId = (int) $item['order_item_id'];
                    $quantity = (int) $item['quantity'];

                    /** @var OrderItem|null $orderItem */
                    $orderItem = $orderItems->get($orderItemId);

                    if ($orderItem === null) {
                        throw ValidationException::withMessages([
                            "splits.{$index}.items" => 'Item tidak berasal dari pesanan ini atau sudah di-void.',
                        ]);
                    }

                    $allocatedQuantities[$orderItemId] = ($allocatedQuantities[$orderItemId] ?? 0) + $quantity;

                    if ($allocatedQuantities[$orderItemId] > $orderItem->quantity) {
                        throw ValidationException::withMessages([
                            "splits.{$index}.items" => sprintf(
                                'Jumlah item "%s" melebihi kuantitas pesanan.',
                                $orderItem->menu_name,
                            ),
                        ]);
                    }

                    $amount = $orderItem->unit_price * $quantity;
                    $baseAmount += $amount;

                    if (isset($splitItems[$orderItemId])) {
                        $splitItems[$orderItemId]['quantity'] += $quantity;
                        $splitItems[$orderItemId]['amount'] += $amount;
                    } else {
                        $splitItems[$orderItemId] = [
                            'order_item_id' => $orderItemId,
                            'quantity' => $quantity,
                            'amount' => $amount,
                        ];
                    }
                }

                $weights[] = $baseAmount;
                $normalized[] = [
                    'label' => $split['label'],
                    'items' => array_values($splitItems),
                ];
            }

            foreach ($orderItems as $orderItem) {
                if (($allocatedQuantities[$orderItem->id] ?? 0) !== $orderItem->quantity) {
                    throw ValidationException::withMessages([
                        'splits' => sprintf(
                            'Semua item harus dibagi, termasuk "%s".',
                            $orderItem->menu_name,
                        ),
                    ]);
                }
            }

            $amounts = $this->allocate((int) $lockedOrder->total_amount, $weights);

            return collect($normalized)
                ->values()
                ->map(function (array $split, int $index) use ($lockedOrder, $amounts): BillSplit {
                    /** @var BillSplit $created */
                    $created = $lockedOrder->billSplits()->create([
                        'type' => BillSplitType::Item,
                        'label' => $split['label'],
                        'amount' => $amounts[$index],
                        'paid_amount' => 0,
                        'sort_order' => $index,
                    ]);

                    $created->items()->createMany($split['items']);

                    return $created;
                });
        });

        $created->each(fn (BillSplit $split) => $split->load('items.orderItem'));

        return $created;
    }

    /**
     * @param  array<int, string>  $labels
     * @return Collection<int, BillSplit>
     */
    public function createByPerson(Order $order, int $personCount, array $labels = []): Collection
    {
        if ($personCount < 2 || $personCount > 50) {
            throw ValidationException::withMessages([
                'person_count' => 'Jumlah orang harus antara 2 dan 50.',
            ]);
        }

        if ($labels !== [] && count($labels) !== $personCount) {
            throw ValidationException::withMessages([
                'labels' => 'Jumlah label harus sama dengan jumlah orang.',
            ]);
        }

        /** @var Collection<int, BillSplit> $created */
        $created = DB::transaction(function () use ($order, $personCount, $labels): Collection {
            $lockedOrder = $this->prepare($order);
            $amounts = $this->allocate(
                (int) $lockedOrder->total_amount,
                array_fill(0, $personCount, 1),
            );

            return collect(range(0, $personCount - 1))
                ->map(function (int $index) use ($lockedOrder, $amounts, $labels): BillSplit {
                    /** @var BillSplit $created */
                    $created = $lockedOrder->billSplits()->create([
                        'type' => BillSplitType::Person,
                        'label' => $labels[$index] ?? 'Orang '.($index + 1),
                        'amount' => $amounts[$index],
                        'paid_amount' => 0,
                        'sort_order' => $index,
                    ]);

                    return $created;
                });
        });

        $created->each(fn (BillSplit $split) => $split->load('items.orderItem'));

        return $created;
    }

    public function delete(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedOrder->paid_amount > 0) {
                abort(Response::HTTP_CONFLICT, 'Split bill tidak dapat dihapus setelah ada pembayaran.');
            }

            if ($lockedOrder->payments()
                ->where('status', PaymentStatus::Pending->value)
                ->exists()) {
                abort(Response::HTTP_CONFLICT, 'Selesaikan pembayaran QRIS yang sedang berjalan terlebih dahulu.');
            }

            BillSplit::query()
                ->where('order_id', $lockedOrder->getKey())
                ->delete();
        });
    }

    private function prepare(Order $order): Order
    {
        /** @var Order $lockedOrder */
        $lockedOrder = Order::query()
            ->whereKey($order->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        if (! $lockedOrder->status->isActive()) {
            abort(Response::HTTP_CONFLICT, 'Pesanan sudah tidak aktif dan tidak dapat dibagi.');
        }

        if ($lockedOrder->payment_status->isSettled()) {
            abort(Response::HTTP_CONFLICT, 'Pesanan sudah dibayar dan tidak dapat dibagi.');
        }

        if ((int) $lockedOrder->paid_amount > 0) {
            abort(Response::HTTP_CONFLICT, 'Tagihan yang sudah menerima pembayaran tidak dapat dibagi ulang.');
        }

        if ($lockedOrder->payments()
            ->where('status', PaymentStatus::Pending->value)
            ->exists()) {
            abort(Response::HTTP_CONFLICT, 'Selesaikan pembayaran QRIS yang sedang berjalan terlebih dahulu.');
        }

        /** @var Collection<int, BillSplit> $existing */
        $existing = $lockedOrder->billSplits()->lockForUpdate()->get();

        if ($existing->contains(fn (BillSplit $split): bool => (int) $split->paid_amount > 0)) {
            abort(Response::HTTP_CONFLICT, 'Split bill yang sudah menerima pembayaran tidak dapat diganti.');
        }

        BillSplit::query()
            ->where('order_id', $lockedOrder->getKey())
            ->delete();

        return $lockedOrder;
    }

    /**
     * Bagi nominal total secara proporsional dan pastikan jumlahnya persis sama.
     *
     * Sisa pembulatan dibagikan ke bobot dengan pecahan terbesar agar selisih
     * antar-split tetap maksimal satu rupiah.
     *
     * @param  array<int, int>  $weights
     * @return array<int, int>
     */
    private function allocate(int $total, array $weights): array
    {
        if ($weights === []) {
            return [];
        }

        $weights = array_values(array_map(fn (int $weight): int => max(0, $weight), $weights));
        $weightSum = array_sum($weights);

        if ($weightSum <= 0) {
            $weights = array_fill(0, count($weights), 1);
            $weightSum = count($weights);
        }

        $total = max(0, $total);
        $allocations = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            $numerator = $total * $weight;
            $allocations[$index] = intdiv($numerator, $weightSum);
            $remainders[$index] = $numerator % $weightSum;
        }

        $remaining = $total - array_sum($allocations);

        if ($remaining > 0) {
            arsort($remainders);
            $keys = array_keys($remainders);

            for ($index = 0; $index < $remaining; $index++) {
                $allocations[$keys[$index % count($keys)]]++;
            }
        }

        ksort($allocations);

        return $allocations;
    }
}

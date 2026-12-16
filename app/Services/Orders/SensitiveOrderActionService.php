<?php

namespace App\Services\Orders;

use App\Enums\PaymentStatus;
use App\Jobs\SendOperationalAlertEmailJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Audit\SensitiveActionLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\Response;

final class SensitiveOrderActionService
{
    public function __construct(private readonly SensitiveActionLogger $logger) {}

    /**
     * @return array{order: Order, item: OrderItem, activity: Activity}
     */
    public function voidItem(Order $order, User $user, ?int $itemId, ?string $itemName, string $reason): array
    {
        return DB::transaction(function () use ($order, $user, $itemId, $itemName, $reason): array {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOrderMutable($lockedOrder);

            $itemQuery = $lockedOrder->items()->lockForUpdate();

            if ($itemId !== null) {
                $item = $itemQuery->whereKey($itemId)->first();
            } elseif ($itemName !== null) {
                $matchingItems = $itemQuery
                    ->where('menu_name', $itemName)
                    ->whereNull('voided_at')
                    ->limit(2)
                    ->get();

                if ($matchingItems->count() > 1) {
                    throw ValidationException::withMessages([
                        'item_id' => 'Nama item cocok dengan lebih dari satu baris. Gunakan item_id agar void tidak salah sasaran.',
                    ]);
                }

                $item = $matchingItems->first();
            } else {
                throw ValidationException::withMessages([
                    'item_id' => 'ID item atau nama item wajib diisi.',
                ]);
            }

            if ($item === null) {
                throw ValidationException::withMessages([
                    'item_id' => 'Item tidak ditemukan pada pesanan ini.',
                ]);
            }

            if ($item->voided_at !== null) {
                abort(Response::HTTP_CONFLICT, 'Item ini sudah pernah di-void.');
            }

            $activeItemsCount = $lockedOrder->items()->whereNull('voided_at')->count();
            if ($activeItemsCount <= 1) {
                abort(Response::HTTP_CONFLICT, 'Item terakhir pada pesanan tidak dapat di-void. Batalkan seluruh pesanan jika diperlukan.');
            }

            if ($lockedOrder->billSplits()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan yang memiliki pembagian tagihan (split bill) tidak dapat di-void item-nya.');
            }

            $item->forceFill([
                'voided_at' => now(),
                'voided_by' => $user->getKey(),
                'void_reason' => $reason,
            ])->save();

            $newSubtotal = (int) $lockedOrder->items()
                ->whereNull('voided_at')
                ->sum('line_total');

            $lockedOrder->subtotal = $newSubtotal;
            if ((int) $lockedOrder->discount_amount > $newSubtotal) {
                $lockedOrder->discount_amount = $newSubtotal;
            }
            $lockedOrder->recalculate();
            $lockedOrder->save();

            $activity = $this->logger->record(
                user: $user,
                action: 'void',
                subject: $item,
                description: sprintf('User "%s" melakukan void item "%s" (qty: %d) pada order #%s. Alasan: %s', $user->name, $item->menu_name, $item->quantity, $lockedOrder->code, $reason),
                properties: [
                    'order_id' => $lockedOrder->getKey(),
                    'order_code' => $lockedOrder->code,
                    'outlet_id' => $lockedOrder->outlet_id,
                    'order_item_id' => $item->getKey(),
                    'menu_id' => $item->menu_id,
                    'menu_name' => $item->menu_name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'amount' => $item->line_total,
                    'voided_at' => $item->voided_at?->toIso8601String(),
                    'voided_by' => $user->getKey(),
                    'reason' => $reason,
                    'subtotal_after' => $lockedOrder->subtotal,
                    'total_after' => $lockedOrder->total_amount,
                    'action_type' => 'void',
                ],
            );

            $result = [
                'order' => $lockedOrder->load(['items', 'openedBy']),
                'item' => $item->fresh(),
                'activity' => $activity,
            ];

            SendOperationalAlertEmailJob::dispatch(
                outletId: (int) $lockedOrder->outlet_id,
                alertTitle: sprintf('Void Item pada %s', $lockedOrder->code),
                summary: sprintf('%s melakukan void %dx %s. Alasan: %s', $user->name, $item->quantity, $item->menu_name, $reason),
                details: [
                    'Kode Pesanan' => $lockedOrder->code,
                    'Item Di-void' => sprintf('%dx %s', $item->quantity, $item->menu_name),
                    'Nilai Void' => 'Rp '.number_format((int) $item->line_total, 0, ',', '.'),
                    'Pelaku' => $user->name,
                    'Alasan' => $reason,
                ],
            )->afterCommit();

            return $result;
        });
    }

    /**
     * @param  array{authorizer_id: int, authorizer_name: string}|null  $authorizer
     * @return array{order: Order, activity: Activity}
     */
    public function applyDiscount(
        Order $order,
        User $user,
        int $discountAmount,
        string $reason,
        ?array $authorizer = null,
    ): array {
        return DB::transaction(function () use ($order, $user, $discountAmount, $reason, $authorizer): array {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOrderMutable($lockedOrder);

            if ($lockedOrder->billSplits()->exists()) {
                abort(Response::HTTP_CONFLICT, 'Pesanan yang memiliki pembagian tagihan tidak dapat diubah diskonnya.');
            }

            $currentSubtotal = (int) $lockedOrder->items()->whereNull('voided_at')->sum('line_total');
            $lockedOrder->subtotal = $currentSubtotal;

            if ($discountAmount > $currentSubtotal) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'Nominal diskon tidak boleh melebihi subtotal pesanan.',
                ]);
            }

            $previousDiscount = (int) $lockedOrder->discount_amount;
            $lockedOrder->discount_amount = $discountAmount;
            $lockedOrder->recalculate();
            $lockedOrder->save();

            $properties = [
                'order_id' => $lockedOrder->getKey(),
                'order_code' => $lockedOrder->code,
                'outlet_id' => $lockedOrder->outlet_id,
                'discount_amount' => $discountAmount,
                'previous_discount_amount' => $previousDiscount,
                'reason' => $reason,
                'subtotal' => $lockedOrder->subtotal,
                'total_amount' => $lockedOrder->total_amount,
                'discounted_by' => $user->getKey(),
                'discounted_at' => now()->toIso8601String(),
                'action_type' => 'discount',
            ];

            if ($authorizer !== null) {
                $properties['authorized_by_id'] = $authorizer['authorizer_id'];
                $properties['authorized_by_name'] = $authorizer['authorizer_name'];
            }

            $activity = $this->logger->record(
                user: $user,
                action: 'discount',
                subject: $lockedOrder,
                description: sprintf('User "%s" memberikan diskon sebesar Rp %s pada order #%s. Alasan: %s', $user->name, number_format($discountAmount, 0, ',', '.'), $lockedOrder->code, $reason),
                properties: $properties,
            );

            return [
                'order' => $lockedOrder->load(['items', 'openedBy']),
                'activity' => $activity,
            ];
        });
    }

    private function assertOrderMutable(Order $order): void
    {
        if (! $order->status->isActive()) {
            abort(Response::HTTP_CONFLICT, 'Pesanan sudah selesai atau dibatalkan dan tidak dapat diubah.');
        }

        if ($order->payment_status->isSettled() || (int) $order->paid_amount > 0) {
            abort(Response::HTTP_CONFLICT, 'Pesanan yang sudah dibayar (sebagian atau lunas) tidak dapat di-void atau didiskon.');
        }

        if ($order->payments()->where('status', PaymentStatus::Pending)->exists()) {
            abort(Response::HTTP_CONFLICT, 'Pesanan memiliki pembayaran yang sedang menunggu konfirmasi.');
        }
    }
}

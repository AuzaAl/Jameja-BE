<?php

namespace App\Services\Promos;

use App\Models\Order;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoucherService
{
    /**
     * Validasi kode voucher tanpa mencatat pemakaian (preview di cart/POS).
     *
     * @return array{voucher: Voucher, discount_amount: int}
     */
    public function validateCode(string $rawCode, int $outletId, int $subtotal): array
    {
        $code = strtoupper(trim($rawCode));

        if ($code === '') {
            throw ValidationException::withMessages([
                'code' => ['Kode voucher wajib diisi.'],
            ]);
        }

        /** @var Voucher|null $voucher */
        $voucher = Voucher::query()->where('code', $code)->first();

        if ($voucher === null) {
            throw ValidationException::withMessages([
                'code' => ['Kode voucher tidak ditemukan.'],
            ]);
        }

        $error = $voucher->validationErrorFor($outletId, $subtotal);

        if ($error !== null) {
            throw ValidationException::withMessages([
                'code' => [$error],
            ]);
        }

        return [
            'voucher' => $voucher,
            'discount_amount' => $voucher->calculateDiscount($subtotal),
        ];
    }

    /**
     * Terapkan kode voucher ke order secara atomik dengan Redis lock + DB transaction
     * untuk mencegah over-redeem kuota saat banyak transaksi bersamaan.
     */
    public function applyToOrder(Order $order, string $rawCode): Order
    {
        $code = strtoupper(trim($rawCode));
        $lock = Cache::lock('jameja:voucher:apply:'.$code, 5);

        /** @var Order $updated */
        $updated = $lock->block(5, function () use ($order, $code): Order {
            return DB::transaction(function () use ($order, $code): Order {
                /** @var Order $lockedOrder */
                $lockedOrder = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

                /** @var Voucher|null $voucher */
                $voucher = Voucher::query()->where('code', $code)->lockForUpdate()->first();

                if ($voucher === null) {
                    throw ValidationException::withMessages([
                        'code' => ['Kode voucher tidak ditemukan.'],
                    ]);
                }

                $error = $voucher->validationErrorFor((int) $lockedOrder->outlet_id, (int) $lockedOrder->subtotal);

                if ($error !== null) {
                    throw ValidationException::withMessages([
                        'code' => [$error],
                    ]);
                }

                $discountAmount = $voucher->calculateDiscount((int) $lockedOrder->subtotal);

                // Lepas voucher sebelumnya jika ada dan berbeda.
                if ($lockedOrder->voucher_id !== null && $lockedOrder->voucher_id !== $voucher->id) {
                    $this->releaseRedemption($lockedOrder);
                }

                $alreadyRedeemed = VoucherRedemption::query()
                    ->where('voucher_id', $voucher->id)
                    ->where('order_id', $lockedOrder->id)
                    ->exists();

                if (! $alreadyRedeemed) {
                    VoucherRedemption::query()->create([
                        'voucher_id' => $voucher->id,
                        'order_id' => $lockedOrder->id,
                        'outlet_id' => $lockedOrder->outlet_id,
                        'discount_amount' => $discountAmount,
                        'redeemed_at' => now(),
                    ]);

                    $voucher->increment('used_count');
                } else {
                    VoucherRedemption::query()
                        ->where('voucher_id', $voucher->id)
                        ->where('order_id', $lockedOrder->id)
                        ->update(['discount_amount' => $discountAmount]);
                }

                $lockedOrder->voucher_id = $voucher->id;
                $lockedOrder->voucher_code = $voucher->code;
                $lockedOrder->discount_amount = $discountAmount;
                $lockedOrder->recalculate();
                $lockedOrder->save();

                return $lockedOrder;
            });
        });

        return $updated;
    }

    public function removeFromOrder(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedOrder->voucher_id !== null) {
                $this->releaseRedemption($lockedOrder);
            }

            $lockedOrder->voucher_id = null;
            $lockedOrder->voucher_code = null;
            $lockedOrder->discount_amount = 0;
            $lockedOrder->recalculate();
            $lockedOrder->save();

            return $lockedOrder;
        });
    }

    private function releaseRedemption(Order $order): void
    {
        if ($order->voucher_id === null) {
            return;
        }

        $deleted = VoucherRedemption::query()
            ->where('voucher_id', $order->voucher_id)
            ->where('order_id', $order->id)
            ->delete();

        if ($deleted > 0) {
            Voucher::query()
                ->whereKey($order->voucher_id)
                ->where('used_count', '>', 0)
                ->decrement('used_count');
        }
    }
}

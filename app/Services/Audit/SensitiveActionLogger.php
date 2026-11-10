<?php

namespace App\Services\Audit;

use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * Service untuk mencatat aksi berisiko / sensitif (void, diskon, tutup meja) ke Activitylog ([05.17]).
 */
final class SensitiveActionLogger
{
    /**
     * Catat aksi void (pembatalan item pesanan yang sudah diproses).
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordVoid(
        User $user,
        Model $subject,
        string $reason,
        array $properties = [],
    ): Activity {
        return $this->record(
            user: $user,
            action: 'void',
            subject: $subject,
            description: sprintf('User "%s" melakukan void pada %s. Alasan: %s', $user->name, class_basename($subject), $reason),
            properties: array_merge($properties, [
                'reason' => $reason,
                'action_type' => 'void',
            ]),
        );
    }

    /**
     * Catat aksi pemberian diskon.
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordDiscount(
        User $user,
        Model $subject,
        int|float $amount,
        string $reason,
        array $properties = [],
    ): Activity {
        return $this->record(
            user: $user,
            action: 'discount',
            subject: $subject,
            description: sprintf('User "%s" memberikan diskon sebesar %s pada %s. Alasan: %s', $user->name, number_format((float) $amount, 0, ',', '.'), class_basename($subject), $reason),
            properties: array_merge($properties, [
                'discount_amount' => $amount,
                'reason' => $reason,
                'action_type' => 'discount',
            ]),
        );
    }

    /**
     * Catat aksi penutupan meja (selesai sesi makan / checkout).
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordTableClose(
        User $user,
        DiningTable $table,
        ?string $reason = null,
        array $properties = [],
    ): Activity {
        return $this->record(
            user: $user,
            action: 'close_table',
            subject: $table,
            description: sprintf('User "%s" menutup sesi meja "%s" (%s).', $user->name, $table->name ?: $table->code, $table->code),
            properties: array_merge($properties, [
                'table_id' => $table->getKey(),
                'table_code' => $table->code,
                'outlet_id' => $table->outlet_id,
                'reason' => $reason,
                'action_type' => 'close_table',
            ]),
        );
    }

    /**
     * Catat penutupan paksa meja yang nyangkut beserta alasan dan pelaku ([11.20]).
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordForceTableClose(
        User $user,
        DiningTable $table,
        string $reason,
        array $properties = [],
    ): Activity {
        return $this->record(
            user: $user,
            action: 'force_close_table',
            subject: $table,
            description: sprintf('User "%s" menutup paksa sesi meja "%s" (%s). Alasan: %s', $user->name, $table->name ?: $table->code, $table->code, $reason),
            properties: array_merge($properties, [
                'table_id' => $table->getKey(),
                'table_code' => $table->code,
                'outlet_id' => $table->outlet_id,
                'reason' => $reason,
                'forced_by' => $user->getKey(),
                'forced_at' => now()->toIso8601String(),
                'action_type' => 'force_close_table',
            ]),
        );
    }

    /**
     * Catat pembatalan satu order beserta pelaku, alasan, dan waktu ([08.9]).
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordOrderCancel(
        User $user,
        Order $order,
        string $reason,
        array $properties = [],
    ): Activity {
        return $this->record(
            user: $user,
            action: 'cancel_order',
            subject: $order,
            description: sprintf('User "%s" membatalkan pesanan "%s". Alasan: %s', $user->name, $order->code, $reason),
            properties: array_merge($properties, [
                'order_id' => $order->getKey(),
                'order_code' => $order->code,
                'outlet_id' => $order->outlet_id,
                'reason' => $reason,
                'cancelled_by' => $user->getKey(),
                'cancelled_at' => now()->toIso8601String(),
                'action_type' => 'cancel_order',
            ]),
        );
    }

    /**
     * Catat refund penuh pembayaran beserta pelaku, nominal, dan alasan.
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordRefund(
        User $user,
        Order $order,
        Payment $payment,
        string $reason,
        array $properties = [],
    ): Activity {
        return $this->record(
            user: $user,
            action: 'refund',
            subject: $order,
            description: sprintf(
                'User "%s" melakukan refund penuh pesanan "%s" sebesar Rp %s. Alasan: %s',
                $user->name,
                $order->code,
                number_format($payment->amount, 0, ',', '.'),
                $reason,
            ),
            properties: array_merge($properties, [
                'order_id' => $order->getKey(),
                'order_code' => $order->code,
                'payment_id' => $payment->getKey(),
                'provider' => $payment->provider,
                'provider_order_id' => $payment->provider_order_id,
                'amount' => $payment->amount,
                'reason' => $reason,
                'refunded_by' => $user->getKey(),
                'refunded_at' => now()->toIso8601String(),
                'action_type' => 'refund',
            ]),
        );
    }

    /**
     * Helper umum pencatatan activitylog untuk aksi sensitif.
     *
     * @param  array<string, mixed>  $properties
     */
    public function record(
        User $user,
        string $action,
        ?Model $subject,
        string $description,
        array $properties = [],
    ): Activity {
        $activityLogger = activity('sensitive_action')
            ->causedBy($user)
            ->withProperties(array_merge($properties, [
                'causer_role' => $user->getRoleNames()->first() ?? 'staff',
                'causer_outlet_id' => $user->outlet_id,
            ]));

        if ($subject !== null) {
            $activityLogger->performedOn($subject);
        }

        $activity = $activityLogger->log($description);

        assert($activity instanceof Activity);

        return $activity;
    }
}

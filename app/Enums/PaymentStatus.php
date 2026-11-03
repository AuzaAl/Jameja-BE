<?php

namespace App\Enums;

enum PaymentStatus: string
{
    /** Belum ada pembayaran. */
    case Unpaid = 'unpaid';

    /** Pembayaran sedang diproses (menunggu konfirmasi gateway). */
    case Pending = 'pending';

    /** Pembayaran berhasil dikonfirmasi. */
    case Paid = 'paid';

    /** Pembayaran dikembalikan (refund). */
    case Refunded = 'refunded';

    /** Pembayaran gagal / expired. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Belum Dibayar',
            self::Pending => 'Menunggu Konfirmasi',
            self::Paid => 'Lunas',
            self::Refunded => 'Dikembalikan',
            self::Failed => 'Gagal',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }

    public function isSettled(): bool
    {
        return $this === self::Paid || $this === self::Refunded;
    }

    public function isFailed(): bool
    {
        return $this === self::Failed;
    }
}

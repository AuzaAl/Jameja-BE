<?php

namespace App\Enums;

enum PaymentStatus: string
{
    /** Belum ada pembayaran. */
    case Unpaid = 'unpaid';

    /** Pembayaran sedang diproses (menunggu konfirmasi gateway). */
    case Pending = 'pending';

    /** Sebagian tagihan sudah dibayar, sisa masih ada ([11.8]). */
    case PartiallyPaid = 'partially_paid';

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
            self::PartiallyPaid => 'Dibayar Sebagian',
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

    /**
     * Status pembayaran berikutnya yang sah ([10.5]).
     *
     * Failed dapat kembali ke Pending saat kasir membuat percobaan QRIS baru,
     * dan dapat menjadi Paid bila notifikasi settlement datang terlambat.
     *
     * @return array<int, self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Unpaid => [self::Pending, self::PartiallyPaid, self::Paid],
            self::Pending => [self::PartiallyPaid, self::Paid, self::Failed],
            self::PartiallyPaid => [self::Pending, self::Paid, self::Failed, self::Refunded],
            self::Failed => [self::Pending, self::PartiallyPaid, self::Paid],
            self::Paid => [self::PartiallyPaid, self::Refunded],
            self::Refunded => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->nextStatuses(), true);
    }
}

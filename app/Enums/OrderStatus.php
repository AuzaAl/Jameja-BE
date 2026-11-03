<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** Pesanan baru dibuat, belum ada item yang diproses. */
    case Pending = 'pending';

    /** Setidaknya satu item sedang disiapkan di dapur/bar. */
    case Preparing = 'preparing';

    /** Semua item siap, menunggu disajikan ke meja. */
    case Ready = 'ready';

    /** Semua item sudah disajikan, menunggu pembayaran. */
    case Served = 'served';

    /** Pesanan sudah dibayar dan ditutup. */
    case Paid = 'paid';

    /** Pesanan dibatalkan sebelum selesai. */
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu',
            self::Preparing => 'Sedang Disiapkan',
            self::Ready => 'Siap Disajikan',
            self::Served => 'Sudah Disajikan',
            self::Paid => 'Selesai / Dibayar',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Status yang dianggap "sesi aktif" di sebuah meja.
     * Digunakan untuk constraint satu sesi aktif per meja.
     *
     * @return array<int, string>
     */
    public static function activeValues(): array
    {
        return [
            self::Pending->value,
            self::Preparing->value,
            self::Ready->value,
            self::Served->value,
        ];
    }

    /**
     * Status terminal (pesanan tidak akan berubah lagi).
     *
     * @return array<int, string>
     */
    public static function terminalValues(): array
    {
        return [
            self::Paid->value,
            self::Cancelled->value,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }

    public function isActive(): bool
    {
        return in_array($this->value, self::activeValues(), true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->value, self::terminalValues(), true);
    }
}

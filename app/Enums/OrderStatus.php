<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** Pesanan baru dibuat, belum ada item yang diproses. */
    case New = 'new';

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
            self::New => 'Pesanan Baru',
            self::Preparing => 'Sedang Disiapkan',
            self::Ready => 'Siap Disajikan',
            self::Served => 'Sudah Disajikan',
            self::Paid => 'Selesai / Dibayar',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Status berikutnya yang sah untuk alur operasional order ([08.7]).
     *
     * @return array<int, self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::New => [self::Preparing, self::Cancelled],
            self::Preparing => [self::Ready, self::Cancelled],
            self::Ready => [self::Served, self::Cancelled],
            self::Served => [self::Paid, self::Cancelled],
            self::Paid, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->nextStatuses(), true);
    }

    public function canBeCancelled(): bool
    {
        return in_array($this, [self::New, self::Preparing, self::Ready, self::Served], true);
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
            self::New->value,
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

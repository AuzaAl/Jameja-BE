<?php

namespace App\Enums;

enum DiningTableStatus: string
{
    case Available = 'available';
    case Occupied = 'occupied';
    case Ordering = 'ordering';
    case Processing = 'processing';
    case Ready = 'ready';
    case Payment = 'payment';
    case Paid = 'paid';
    case Reserved = 'reserved';
    case Inactive = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Tersedia',
            self::Occupied => 'Terisi',
            self::Ordering => 'Memesan',
            self::Processing => 'Diproses',
            self::Ready => 'Siap',
            self::Payment => 'Pembayaran',
            self::Paid => 'Sudah Dibayar, Belum Ditutup',
            self::Reserved => 'Dipesan',
            self::Inactive => 'Nonaktif',
        };
    }

    /**
     * Status berikutnya yang sah menurut alur layanan meja ([07.4]).
     *
     * @return array<int, self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Available => [self::Occupied],
            self::Occupied => [self::Ordering, self::Paid],
            self::Ordering => [self::Processing, self::Paid],
            self::Processing => [self::Ready, self::Paid],
            self::Ready => [self::Payment, self::Paid],
            self::Payment => [self::Paid, self::Available],
            self::Paid => [self::Available],
            self::Reserved => [self::Occupied],
            self::Inactive => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->nextStatuses(), true);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $status): string => $status->value, self::cases());
    }
}

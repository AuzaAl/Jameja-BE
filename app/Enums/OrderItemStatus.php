<?php

namespace App\Enums;

enum OrderItemStatus: string
{
    case New = 'new';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Served = 'served';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Pesanan Baru',
            self::Preparing => 'Sedang Disiapkan',
            self::Ready => 'Siap Disajikan',
            self::Served => 'Sudah Disajikan',
        };
    }

    /**
     * @return array<int, self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::New => [self::Preparing, self::Ready],
            self::Preparing => [self::Ready],
            self::Ready => [self::Served],
            self::Served => [],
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

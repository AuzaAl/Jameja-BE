<?php

namespace App\Enums;

enum Station: string
{
    case Kitchen = 'kitchen';
    case Bar = 'bar';

    public function label(): string
    {
        return match ($this) {
            self::Kitchen => 'Dapur',
            self::Bar => 'Bar',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $station): string => $station->value, self::cases());
    }
}

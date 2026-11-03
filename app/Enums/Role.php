<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Kasir = 'kasir';
    case Waiter = 'waiter';
    case Kitchen = 'kitchen';
    case Bar = 'bar';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Kasir => 'Kasir',
            self::Waiter => 'Waiter',
            self::Kitchen => 'Dapur',
            self::Bar => 'Bar',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $role): string => $role->value, self::cases());
    }
}

<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Supervisor = 'supervisor';
    case Kasir = 'kasir';
    case Waiter = 'waiter';
    case Kitchen = 'kitchen';
    case Bar = 'bar';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Supervisor => 'Supervisor',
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

    /**
     * Role yang dapat dikelola lewat API staff (admin pusat dikelola terpisah).
     *
     * @return array<int, self>
     */
    public static function staffCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $role): bool => $role !== self::Admin,
        ));
    }

    /**
     * @return array<int, string>
     */
    public static function staffValues(): array
    {
        return array_map(fn (self $role): string => $role->value, self::staffCases());
    }
}

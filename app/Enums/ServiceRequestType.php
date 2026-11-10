<?php

namespace App\Enums;

enum ServiceRequestType: string
{
    case CallWaiter = 'call_waiter';
    case RequestBill = 'request_bill';

    public function label(): string
    {
        return match ($this) {
            self::CallWaiter => 'Panggil Pelayan',
            self::RequestBill => 'Minta Bill',
        };
    }

    public function requiresActiveSession(): bool
    {
        return $this === self::RequestBill;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $type): string => $type->value, self::cases());
    }
}

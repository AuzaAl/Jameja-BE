<?php

namespace App\Enums;

enum BillSplitType: string
{
    case Item = 'item';
    case Person = 'person';

    public function label(): string
    {
        return match ($this) {
            self::Item => 'Per Item',
            self::Person => 'Per Orang',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $type): string => $type->value, self::cases());
    }
}

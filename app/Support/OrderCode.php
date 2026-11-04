<?php

namespace App\Support;

use Illuminate\Support\Str;

final class OrderCode
{
    public static function generate(): string
    {
        return 'ORD-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
    }
}

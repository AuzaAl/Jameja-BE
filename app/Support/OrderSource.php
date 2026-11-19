<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;

final class OrderSource
{
    public static function resolve(?User $openedBy, string $openedVia): string
    {
        if ($openedVia === 'qr') {
            return 'qr';
        }

        if ($openedBy?->hasRole(Role::Waiter->value)) {
            return 'waiter';
        }

        return 'cashier';
    }
}

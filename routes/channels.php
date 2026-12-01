<?php

use App\Enums\Role;
use App\Models\User;
use App\Support\RealtimeChannels;
use Illuminate\Support\Facades\Broadcast;

$channelOptions = ['guards' => ['sanctum', 'web']];

Broadcast::channel('App.Models.User.{id}', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
}, $channelOptions);

Broadcast::channel(RealtimeChannels::KDS_KITCHEN, function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value, Role::Kitchen->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel(RealtimeChannels::KDS_BAR, function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value, Role::Bar->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel(RealtimeChannels::TABLES, function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value, Role::Kasir->value, Role::Waiter->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel(RealtimeChannels::ORDERS, function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value, Role::Kasir->value, Role::Waiter->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel(RealtimeChannels::CASHIER, function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value, Role::Kasir->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel(RealtimeChannels::WAITER, function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Supervisor->value, Role::Waiter->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

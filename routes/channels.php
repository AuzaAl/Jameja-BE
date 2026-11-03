<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

$channelOptions = ['guards' => ['sanctum', 'web']];

Broadcast::channel('App.Models.User.{id}', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
}, $channelOptions);

Broadcast::channel('outlet.{outletId}.kds.kitchen', function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Kitchen->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel('outlet.{outletId}.kds.bar', function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Bar->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel('outlet.{outletId}.tables', function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value, Role::Waiter->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

Broadcast::channel('outlet.{outletId}.orders', function (User $user, int|string $outletId): bool {
    return $user->hasAnyRole([Role::Admin->value, Role::Kasir->value, Role::Waiter->value])
        && $user->canAccessOutlet((int) $outletId);
}, $channelOptions);

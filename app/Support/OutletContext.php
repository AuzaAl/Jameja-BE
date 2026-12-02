<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Menyimpan outlet aktif per device.
 *
 * Token API menyimpan outlet_id di personal_access_tokens, sedangkan SPA
 * berbasis cookie menyimpannya di session. Keduanya dibaca lewat service ini.
 */
final class OutletContext
{
    public const SESSION_KEY = 'auth.outlet_id';

    public function id(Request $request): ?int
    {
        $user = $request->user();

        if ($user === null || ! $user->is_active) {
            return null;
        }

        $token = $this->accessToken($request);

        if ($token !== null) {
            $outletId = $token->getAttribute('outlet_id');

            if ($outletId !== null) {
                $id = (int) $outletId;

                if ($this->isAccessibleActiveOutlet($user, $id)) {
                    return $id;
                }

                $token->forceFill(['outlet_id' => null])->save();
            }
        }

        if ($request->hasSession()) {
            $outletId = $request->session()->get(self::SESSION_KEY);

            if ($outletId !== null) {
                $id = (int) $outletId;

                if ($this->isAccessibleActiveOutlet($user, $id)) {
                    return $id;
                }

                $request->session()->forget(self::SESSION_KEY);
            }
        }

        if (! $user->hasRole(Role::Admin->value) && $user->outlet_id !== null) {
            $assignedId = (int) $user->outlet_id;

            if ($this->isAccessibleActiveOutlet($user, $assignedId)) {
                return $assignedId;
            }
        }

        return null;
    }

    private function isAccessibleActiveOutlet(User $user, int $outletId): bool
    {
        if (! $user->canAccessOutlet($outletId)) {
            return false;
        }

        return Outlet::query()
            ->whereKey($outletId)
            ->where('is_active', true)
            ->exists();
    }

    public function outlet(Request $request): ?Outlet
    {
        $outletId = $this->id($request);

        if ($outletId === null) {
            return null;
        }

        return Outlet::query()->find($outletId);
    }

    public function set(Request $request, Outlet $outlet): void
    {
        $token = $this->accessToken($request);

        if ($token !== null) {
            $token->forceFill(['outlet_id' => $outlet->getKey()])->save();
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $outlet->getKey());
        }
    }

    public function clear(Request $request): void
    {
        $token = $this->accessToken($request);

        if ($token !== null) {
            $token->forceFill(['outlet_id' => null])->save();
        }

        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);
        }
    }

    private function accessToken(Request $request): ?PersonalAccessToken
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }
}

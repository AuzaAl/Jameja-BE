<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Outlet;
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
        $token = $this->accessToken($request);

        if ($token !== null) {
            $outletId = $token->getAttribute('outlet_id');

            if ($outletId !== null) {
                return (int) $outletId;
            }
        }

        if ($request->hasSession()) {
            $outletId = $request->session()->get(self::SESSION_KEY);

            if ($outletId !== null) {
                return (int) $outletId;
            }
        }

        $user = $request->user();

        if ($user !== null && ! $user->hasRole(Role::Admin->value) && $user->outlet_id !== null) {
            return (int) $user->outlet_id;
        }

        return null;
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

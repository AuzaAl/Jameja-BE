<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Aktivitas terakhir dan auto-lock per device.
 */
final class SessionActivity
{
    public const SESSION_KEY = 'auth.last_activity_at';

    public function lastActivity(Request $request): ?Carbon
    {
        $token = $this->accessToken($request);

        if ($token !== null) {
            $value = $token->getAttribute('last_activity_at');

            return is_string($value) ? Carbon::parse($value) : null;
        }

        if ($request->hasSession()) {
            $value = $request->session()->get(self::SESSION_KEY);

            return is_string($value) ? Carbon::parse($value) : null;
        }

        return null;
    }

    public function isLocked(Request $request): bool
    {
        $minutes = (int) config('auth.session_lock_minutes', 15);

        if ($minutes <= 0) {
            return false;
        }

        $lastActivity = $this->lastActivity($request);

        if ($lastActivity === null) {
            return false;
        }

        return $lastActivity->copy()->addMinutes($minutes)->isPast();
    }

    public function touch(Request $request): void
    {
        $token = $this->accessToken($request);

        if ($token !== null) {
            $token->forceFill(['last_activity_at' => now()])->save();
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, now()->toIso8601String());
        }
    }

    public function forget(Request $request): void
    {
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

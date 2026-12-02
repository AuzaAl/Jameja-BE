<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\UnlockRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\SupervisorStepUp;
use App\Services\Auth\TokenService;
use App\Support\ApiResponse;
use App\Support\SessionActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class UnlockController
{
    public function __invoke(
        UnlockRequest $request,
        SessionActivity $activity,
        SupervisorStepUp $stepUp,
        TokenService $tokens,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $user->is_active) {
            $tokens->revokeCurrent($request);

            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return ApiResponse::error(
                'Akun Anda tidak aktif. Hubungi admin.',
                Response::HTTP_FORBIDDEN,
                null,
                null,
                'account_inactive',
            );
        }

        if (! $activity->isLocked($request)) {
            $activity->touch($request);

            return ApiResponse::success(['locked' => false], 'Sesi tidak terkunci.');
        }

        $pin = $request->filled('pin') ? $request->string('pin')->toString() : null;
        $hasPassword = $request->filled('password');

        if ($pin !== null && ! $hasPassword && ! $user->canUsePin()) {
            return ApiResponse::error(
                'Buka sesi dengan PIN hanya tersedia untuk supervisor, kasir, dan waiter.',
                Response::HTTP_FORBIDDEN,
                null,
                null,
                'pin_not_allowed',
            );
        }

        if ($pin !== null && $user->canUsePin()) {
            if ($user->isPinLocked()) {
                return ApiResponse::error(
                    'PIN terkunci sementara karena terlalu banyak percobaan.',
                    Response::HTTP_LOCKED,
                    null,
                    [
                        'locked_until' => $user->pinLockedUntilIso(),
                        'retry_after_seconds' => $user->pinLockRemainingSeconds(),
                    ],
                    'pin_locked',
                );
            }

            if ($user->pin === null || ! Hash::check($pin, $user->pin)) {
                $user->registerFailedPinAttempt();

                if ($user->isPinLocked()) {
                    return ApiResponse::error(
                        'PIN terkunci sementara karena terlalu banyak percobaan.',
                        Response::HTTP_LOCKED,
                        null,
                        [
                            'locked_until' => $user->pinLockedUntilIso(),
                            'retry_after_seconds' => $user->pinLockRemainingSeconds(),
                        ],
                        'pin_locked',
                    );
                }

                return ApiResponse::error(
                    'PIN salah.',
                    Response::HTTP_UNAUTHORIZED,
                    null,
                    null,
                    'invalid_pin',
                );
            }

            $user->clearPinFailures();
        } else {
            $pwdLockKey = sprintf('auth:unlock:pwd:%d', $user->getKey());
            $remainingPwdLock = $stepUp->remainingLockSeconds($pwdLockKey);

            if ($remainingPwdLock > 0) {
                return $stepUp->lockedResponse(
                    $remainingPwdLock,
                    'unlock_locked',
                    'Buka kunci sesi terkunci sementara karena terlalu banyak percobaan password.',
                );
            }

            if (! Hash::check($request->string('password'), $user->password)) {
                $maxAttempts = max(1, (int) config('auth.pin.max_attempts', 5));
                $lockMinutes = max(1, (int) config('auth.pin.lock_minutes', 5));
                $lockedNow = $stepUp->recordFailure($pwdLockKey, $maxAttempts, $lockMinutes);

                if ($lockedNow > 0) {
                    return $stepUp->lockedResponse(
                        $lockedNow,
                        'unlock_locked',
                        'Buka kunci sesi terkunci sementara karena terlalu banyak percobaan password.',
                    );
                }

                return ApiResponse::error(
                    'Password salah.',
                    Response::HTTP_UNAUTHORIZED,
                    null,
                    null,
                    'invalid_credentials',
                );
            }

            $stepUp->clearFailures($pwdLockKey);
        }

        $activity->touch($request);
        $user->loadMissing('outlet');

        return ApiResponse::success([
            'locked' => false,
            'user' => new UserResource($user),
        ], 'Sesi berhasil dibuka.');
    }
}

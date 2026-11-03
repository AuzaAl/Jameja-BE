<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\UnlockRequest;
use App\Http\Resources\UserResource;
use App\Support\ApiResponse;
use App\Support\SessionActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class UnlockController
{
    public function __invoke(
        UnlockRequest $request,
        SessionActivity $activity,
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::unauthorized();
        }

        if (! $activity->isLocked($request)) {
            $activity->touch($request);

            return ApiResponse::success(['locked' => false], 'Sesi tidak terkunci.');
        }

        $pin = $request->filled('pin') ? $request->string('pin')->toString() : null;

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
        } elseif (! Hash::check($request->string('password'), $user->password)) {
            return ApiResponse::error(
                'Password salah.',
                Response::HTTP_UNAUTHORIZED,
                null,
                null,
                'invalid_credentials',
            );
        }

        $activity->touch($request);
        $user->loadMissing('outlet');

        return ApiResponse::success([
            'locked' => false,
            'user' => new UserResource($user),
        ], 'Sesi berhasil dibuka.');
    }
}

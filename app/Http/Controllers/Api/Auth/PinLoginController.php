<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\PinLoginRequest;
use App\Models\User;
use App\Services\Auth\AuthPayload;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class PinLoginController
{
    public function __invoke(PinLoginRequest $request, AuthPayload $payload): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email'))->first();

        if ($user === null) {
            return ApiResponse::error(
                'Email atau PIN salah.',
                Response::HTTP_UNAUTHORIZED,
                null,
                null,
                'invalid_pin',
            );
        }

        if (! $user->canUsePin()) {
            return ApiResponse::error(
                'Login PIN hanya tersedia untuk supervisor, kasir, dan waiter.',
                Response::HTTP_FORBIDDEN,
                null,
                null,
                'pin_not_allowed',
            );
        }

        if ($user->isPinLocked()) {
            return $this->lockedResponse($user);
        }

        $pin = $request->string('pin')->toString();
        $valid = $user->pin !== null && Hash::check($pin, $user->pin);

        if (! $valid) {
            $user->registerFailedPinAttempt();

            if ($user->isPinLocked()) {
                return $this->lockedResponse($user);
            }

            return ApiResponse::error(
                'Email atau PIN salah.',
                Response::HTTP_UNAUTHORIZED,
                null,
                null,
                'invalid_pin',
            );
        }

        if (! $user->is_active) {
            return ApiResponse::error(
                'Akun Anda tidak aktif. Hubungi admin.',
                Response::HTTP_FORBIDDEN,
                null,
                null,
                'account_inactive',
            );
        }

        $user->clearPinFailures();

        $deviceName = $request->filled('device_name')
            ? $request->string('device_name')->toString()
            : 'staff-api-pin';

        return ApiResponse::success(
            $payload->build($user, $request, $deviceName),
            'Login PIN berhasil.',
        );
    }

    private function lockedResponse(User $user): JsonResponse
    {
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
}

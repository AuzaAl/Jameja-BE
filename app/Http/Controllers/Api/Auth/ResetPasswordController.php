<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

class ResetPasswordController
{
    public function __invoke(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'must_change_password' => false,
                    'password_changed_at' => now(),
                    'pin_failed_attempts' => 0,
                    'pin_locked_until' => null,
                ])->save();

                $user->tokens()->delete();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return ApiResponse::error(
                (string) __($status),
                422,
                ['email' => [(string) __($status)]],
                null,
                'password_reset_failed',
            );
        }

        return ApiResponse::success(null, 'Password berhasil direset. Silakan login kembali.');
    }
}

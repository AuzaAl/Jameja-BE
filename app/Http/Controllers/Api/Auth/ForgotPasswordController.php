<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController
{
    public function __invoke(ForgotPasswordRequest $request): JsonResponse
    {
        Password::sendResetLink(
            $request->only('email'),
            function (User $user, string $token): string {
                if ($user->is_active) {
                    $user->sendPasswordResetNotification($token);
                }

                return Password::RESET_LINK_SENT;
            },
        );

        return ApiResponse::success(
            null,
            'Jika email terdaftar, tautan reset password telah dikirim.',
        );
    }
}

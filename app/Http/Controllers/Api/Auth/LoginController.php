<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Auth\AuthPayload;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class LoginController
{
    public function __invoke(LoginRequest $request, AuthPayload $payload): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email'))->first();

        if ($user === null || ! Hash::check($request->string('password'), $user->password)) {
            return ApiResponse::error(
                'Email atau password salah.',
                Response::HTTP_UNAUTHORIZED,
                null,
                null,
                'invalid_credentials',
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

        $deviceName = $request->filled('device_name')
            ? $request->string('device_name')->toString()
            : 'staff-api';

        return ApiResponse::success(
            $payload->build($user, $request, $deviceName),
            'Login berhasil.',
        );
    }
}

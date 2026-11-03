<?php

namespace App\Http\Controllers\Api\Auth;

use App\Services\Auth\TokenService;
use App\Support\ApiResponse;
use App\Support\SessionActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutController
{
    public function __invoke(
        Request $request,
        TokenService $tokens,
        SessionActivity $activity,
    ): JsonResponse {
        $tokens->revokeCurrent($request);

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $activity->forget($request);

        return ApiResponse::success(null, 'Logout berhasil.');
    }
}

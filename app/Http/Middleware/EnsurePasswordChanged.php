<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return ApiResponse::error(
                'Anda harus mengganti password sebelum melanjutkan.',
                Response::HTTP_FORBIDDEN,
                null,
                ['must_change_password' => true],
                'password_change_required',
            );
        }

        return $next($request);
    }
}

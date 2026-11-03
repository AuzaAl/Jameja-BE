<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\SessionActivity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSessionUnlocked
{
    public function __construct(private readonly SessionActivity $activity) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->activity->isLocked($request)) {
            $this->activity->touch($request);

            return $next($request);
        }

        return ApiResponse::error(
            'Sesi terkunci karena tidak ada aktivitas. Silakan buka dengan password atau PIN.',
            Response::HTTP_LOCKED,
            null,
            ['last_activity_at' => $this->activity->lastActivity($request)?->toIso8601String()],
            'session_locked',
        );
    }
}

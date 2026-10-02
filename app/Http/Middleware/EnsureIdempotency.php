<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key middleware ([01.14]).
 *
 * Clients submitting orders or payment callbacks send a unique
 * `Idempotency-Key` header. If the same key is seen again within the
 * TTL window, the stored response is replayed instead of re-executing
 * the request — preventing double orders / double PAID on retry.
 *
 * Only applies to state-changing verbs (POST/PUT/PATCH/DELETE).
 * Requests without the header pass through untouched (key is optional
 * until domain endpoints enforce it).
 */
class EnsureIdempotency
{
    private const TTL_SECONDS = 86400; // 24h

    private const HEADER = 'Idempotency-Key';

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = trim((string) $request->header(self::HEADER, ''));

        if ($key === '') {
            return $next($request);
        }

        $cacheKey = 'idempotency:'.sha1($request->user()?->getAuthIdentifier().'|'.$request->path().'|'.$key);

        if (Cache::has($cacheKey)) {
            $stored = Cache::get($cacheKey);

            return response()->json($stored['body'] ?? null, $stored['status'] ?? 200)
                ->header('Idempotent-Replayed', 'true');
        }

        /** @var Response $response */
        $response = $next($request);

        if (! $response instanceof HttpResponse && ! $response instanceof JsonResponse) {
            return $response;
        }

        // Only cache successful JSON responses.
        $status = $response->getStatusCode();
        $contentType = $response->headers->get('Content-Type', '');
        if ($status >= 200 && $status < 300 && str_contains($contentType, 'application/json')) {
            $decoded = json_decode($response->getContent() ?: 'null', true);
            Cache::put($cacheKey, ['status' => $status, 'body' => $decoded], self::TTL_SECONDS);
        }

        $response->header('Idempotent-Replayed', 'false');

        return $response;
    }
}

<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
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

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = trim((string) $request->header(self::HEADER, ''));

        if ($key === '') {
            if ($mode === 'required') {
                return ApiResponse::error(
                    'Header Idempotency-Key wajib diisi untuk mencegah duplikasi pesanan.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['Idempotency-Key' => ['Header Idempotency-Key wajib diisi.']],
                    null,
                    'idempotency_key_required',
                );
            }

            return $next($request);
        }

        $cacheKey = 'idempotency:'.sha1($request->user()?->getAuthIdentifier().'|'.$request->path().'|'.$key);

        $stored = Cache::get($cacheKey);

        if (is_array($stored)) {
            if (($stored['status'] ?? null) === 'processing') {
                return ApiResponse::error(
                    'Permintaan sedang diproses. Silakan tunggu.',
                    Response::HTTP_CONFLICT,
                    null,
                    null,
                    'idempotency_conflict',
                );
            }

            return response()->json($stored['body'] ?? null, (int) ($stored['status'] ?? 200))
                ->header('Idempotent-Replayed', 'true');
        }

        // Lock for 15s during execution to prevent race condition.
        Cache::put($cacheKey, ['status' => 'processing', 'body' => null], 15);

        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (\Throwable $exception) {
            Cache::forget($cacheKey);

            throw $exception;
        }

        if (! $response instanceof HttpResponse && ! $response instanceof JsonResponse) {
            Cache::forget($cacheKey);

            return $response;
        }

        // Only cache successful JSON responses. Clear failed state so client can retry.
        $status = $response->getStatusCode();
        $contentType = $response->headers->get('Content-Type', '');
        if ($status >= 200 && $status < 300 && str_contains($contentType, 'application/json')) {
            $decoded = json_decode($response->getContent() ?: 'null', true);
            Cache::put($cacheKey, ['status' => $status, 'body' => $decoded], self::TTL_SECONDS);
        } else {
            Cache::forget($cacheKey);
        }

        $response->header('Idempotent-Replayed', 'false');

        return $response;
    }
}

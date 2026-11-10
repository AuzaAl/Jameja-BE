<?php

namespace App\Http\Middleware;

use App\Support\OutletContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AssignRequestId
{
    private const HEADER = 'X-Request-ID';

    /**
     * @var array<int, string>
     */
    private const IGNORED_PATHS = [
        'api/health',
        'up',
        'pulse*',
    ];

    public function __construct(private readonly OutletContext $outletContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->requestId($request);

        Context::add([
            'request_id' => $requestId,
            'http_method' => $request->method(),
            'http_path' => '/'.$request->path(),
            'ip' => $request->ip(),
        ]);

        $startedAt = hrtime(true);
        $status = Response::HTTP_INTERNAL_SERVER_ERROR;
        $exception = null;

        try {
            $response = $next($request);
            $status = $response->getStatusCode();
            $response->headers->set(self::HEADER, $requestId);

            return $response;
        } catch (Throwable $e) {
            $exception = $e;
            $status = $this->statusFor($e);

            throw $e;
        } finally {
            $this->logRequest($request, $requestId, $startedAt, $status, $exception);
        }
    }

    private function requestId(Request $request): string
    {
        $requestId = $request->headers->get(self::HEADER);

        if (is_string($requestId) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $requestId) === 1) {
            return $requestId;
        }

        return (string) Str::uuid();
    }

    private function statusFor(Throwable $e): int
    {
        return match (true) {
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            $e instanceof ValidationException => (int) $e->status,
            $e instanceof AuthenticationException => Response::HTTP_UNAUTHORIZED,
            $e instanceof AuthorizationException => $e->status() ?? Response::HTTP_FORBIDDEN,
            default => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
    }

    private function logRequest(Request $request, string $requestId, int $startedAt, int $status, ?Throwable $exception): void
    {
        if (! config('logging.http.enabled', true) || $request->is(...self::IGNORED_PATHS)) {
            return;
        }

        $context = [
            'request_id' => $requestId,
            'http_method' => $request->method(),
            'http_path' => '/'.$request->path(),
            'status' => $status,
            'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'user_id' => $request->user()?->getAuthIdentifier(),
            'outlet_id' => $this->outletContext->id($request),
        ];

        if ($exception !== null) {
            $context['exception'] = $exception::class;
        }

        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            Log::error('request.completed', $context);
        } elseif ($status >= Response::HTTP_BAD_REQUEST) {
            Log::warning('request.completed', $context);
        } else {
            Log::info('request.completed', $context);
        }
    }
}

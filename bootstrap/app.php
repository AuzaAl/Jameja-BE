<?php

use App\Exceptions\Payments\InvalidPaymentNotificationException;
use App\Exceptions\Payments\PaymentGatewayException;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureOutletSelected;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureSessionUnlocked;
use App\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', 'auth:sanctum', 'session.unlocked', 'password.changed']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Respect reverse-proxy headers (X-Forwarded-For/Proto) so rate limits & HSTS see real clients.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'));

        // [14.3] Correlate every request log with its response via `X-Request-ID`.
        $middleware->append(AssignRequestId::class);
        $middleware->append(AddSecurityHeaders::class);

        // [01.14] Replay-safe order/payment submits via `Idempotency-Key` header.
        $middleware->alias([
            'idempotency' => EnsureIdempotency::class,
            'session.unlocked' => EnsureSessionUnlocked::class,
            'password.changed' => EnsurePasswordChanged::class,
            'outlet.selected' => EnsureOutletSelected::class,
        ]);

        // Sanctum SPA: stateful (cookie) auth for first-party Next.js frontend.
        $middleware->statefulApi();

        // Global baseline throttle for every API route; route-specific limiters
        // (login, qr, webhook) still apply on top.
        $middleware->throttleApi();

        // Echo/Reverb auth can use Bearer tokens without CSRF mismatch.
        $middleware->validateCsrfTokens(except: ['broadcasting/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // [01.13] API errors always return the uniform JSON envelope, never HTML.
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is('api/*')
            || $request->is('broadcasting/*')
            || $request->expectsJson());

        $exceptions->respond(function (Response $response): Response {
            $requestId = Context::get('request_id');

            if (is_string($requestId) && $requestId !== '') {
                $response->headers->set('X-Request-ID', $requestId);
            }

            return $response;
        });

        $isApi = fn (Request $request) => $request->is('api/*')
            || $request->is('broadcasting/*')
            || $request->expectsJson();

        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return ApiResponse::validationError($e->errors(), $e->getMessage() ?: 'Validation failed');
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return ApiResponse::unauthorized();
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return ApiResponse::notFound();
        });

        $exceptions->render(function (InvalidPaymentNotificationException $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return ApiResponse::error(
                $e->getMessage(),
                $e->httpStatus,
                null,
                null,
                'invalid_payment_notification',
            );
        });

        $exceptions->render(function (PaymentGatewayException $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return ApiResponse::error(
                $e->getMessage(),
                Response::HTTP_BAD_GATEWAY,
                null,
                null,
                'payment_gateway_error',
            );
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            $status = $e->getStatusCode();
            $message = $e->getMessage() !== '' ? $e->getMessage() : 'Request failed';

            return ApiResponse::error($message, $status);
        });
    })->create();

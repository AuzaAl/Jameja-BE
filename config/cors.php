<?php

$configuredOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('CORS_ALLOWED_ORIGIN', ''))),
)));

$localOrigins = env('APP_ENV', 'production') !== 'production'
    ? ['http://localhost:3000', 'http://127.0.0.1:3000']
    : [];

$exposedHeaders = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env(
        'CORS_EXPOSED_HEADERS',
        env('CORS_EXPOSE_HEADERS', 'Idempotent-Replayed,X-Request-ID,Retry-After'),
    )),
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => [
        'api/*',
        'broadcasting/*',
        'sanctum/csrf-cookie',
    ],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        [env('FRONTEND_URL', 'http://localhost:3000')],
        $configuredOrigins,
        $localOrigins,
    )))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Idempotency-Key',
        'Origin',
        'X-Requested-With',
        'X-CSRF-TOKEN',
        'X-XSRF-TOKEN',
        'X-Request-ID',
        'X-Qr-Session',
    ],

    'exposed_headers' => $exposedHeaders,

    'max_age' => 3600,

    'supports_credentials' => filter_var(
        env('CORS_ALLOW_CREDENTIALS', true),
        FILTER_VALIDATE_BOOLEAN,
    ),

];

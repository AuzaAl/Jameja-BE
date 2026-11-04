<?php

$midtransProduction = (bool) env('MIDTRANS_IS_PRODUCTION', false);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Payment Gateway
    |--------------------------------------------------------------------------
    |
    | Driver names are resolved in AppServiceProvider. Only code-level changes
    | are needed when adding a new gateway implementation; domain services
    | depend on the PaymentGateway contract, not the provider.
    |
    */

    'default' => strtolower((string) env('PAYMENT_GATEWAY', 'midtrans')),

    /*
    |--------------------------------------------------------------------------
    | Webhook Idempotency
    |--------------------------------------------------------------------------
    */

    'idempotency_enabled' => (bool) env('PAYMENT_IDEMPOTENCY_ENABLED', true),

    'webhook_url' => env('PAYMENT_WEBHOOK_URL', env('APP_URL').'/api/webhooks/payment'),

    /*
    |--------------------------------------------------------------------------
    | Gateways
    |--------------------------------------------------------------------------
    */

    'gateways' => [

        'midtrans' => [
            'client_key' => env('MIDTRANS_CLIENT_KEY'),
            'server_key' => env('MIDTRANS_SERVER_KEY'),
            'is_production' => $midtransProduction,
            'base_url' => env('MIDTRANS_BASE_URL')
                ?: ($midtransProduction ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com'),
            'qris_expiry_minutes' => (int) env('MIDTRANS_QRIS_EXPIRY_MINUTES', 15),
            'timeout' => (int) env('MIDTRANS_TIMEOUT', 15),
        ],

    ],

];

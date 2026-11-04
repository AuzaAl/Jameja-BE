<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Print Agent
    |--------------------------------------------------------------------------
    |
    | Printing is delegated to a local print agent (QZ Tray / ESC-POS bridge)
    | through the queued printing job. Keep this disabled when no agent is
    | available; API requests must never talk to a printer directly.
    |
    */

    'enabled' => (bool) env('PRINT_AGENT_ENABLED', false),

    'receipts_enabled' => (bool) env('PRINT_RECEIPT_ENABLED', false),

    'queue' => env('PRINT_QUEUE', 'printing'),

    'agent_url' => env('PRINT_AGENT_URL', 'http://localhost:8080'),

    'agent_token' => env('PRINT_AGENT_TOKEN'),

    'timeout' => (int) env('PRINT_AGENT_TIMEOUT', 10),

    'templates' => [
        'receipt' => env('PRINT_RECEIPT_TEMPLATE', 'default_receipt.blade.php'),
        'station_ticket' => env(
            'PRINT_STATION_TICKET_TEMPLATE',
            env('PRINT_KITCHEN_TICKET_TEMPLATE', 'default_kitchen_ticket.blade.php'),
        ),
    ],

    'printer' => [
        'type' => env('PRINTER_TYPE', 'ESC_POS'),
        'width' => env('PRINTER_WIDTH', '58mm'),
        'font_a' => env('PRINTER_FONT_A', 'DEFAULT'),
    ],

];

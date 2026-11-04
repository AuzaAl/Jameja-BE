<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Table QR Code
    |--------------------------------------------------------------------------
    |
    | Base URL encoded into every table QR. The table code and its secret
    | qr_token are appended as query parameters by TableQrService.
    |
    */

    'base_url' => env('QR_BASE_URL', rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost')), '/').'/qr'),

    'size' => (int) env('QR_CODE_SIZE', 300),

    // Margin is measured in QR modules (not pixels).
    'margin' => (int) env('QR_CODE_MARGIN', 4),

    'error_correction_level' => env('QR_CODE_ERROR_CORRECT_LEVEL', 'H'),

];

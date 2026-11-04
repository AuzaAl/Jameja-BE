<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Auto-open table session on QR
    |--------------------------------------------------------------------------
    |
    | When enabled, the first POST to the public QR session endpoint creates a
    | table session automatically for restaurants that do not want staff to
    | open every table manually ([07.3]).
    |
    */

    'auto_open_session_on_qr' => (bool) env('TABLE_AUTO_OPEN_SESSION_ON_QR', false),

];

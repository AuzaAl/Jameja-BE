<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Realtime Broadcast Queue
    |--------------------------------------------------------------------------
    |
    | Broadcasting events are queued so API requests never wait for Reverb.
    | Horizon must supervise this queue; see config/horizon.php.
    |
    */

    'queue' => env('REALTIME_QUEUE', 'realtime'),

];

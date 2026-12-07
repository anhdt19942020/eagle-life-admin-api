<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Orders List Diagnostic Timing
    |--------------------------------------------------------------------------
    |
    | Opt-in monotonic hrtime(true) timing instrumentation for GET /api/orders.
    | Kept strictly disabled by default so normal requests incur zero overhead.
    |
    */

    'diagnostic_timing' => [
        'enabled' => filter_var(env('ORDERS_DIAGNOSTIC_TIMING_ENABLED', false), FILTER_VALIDATE_BOOL),
        'min_duration_ms' => max(0.0, (float) env('ORDERS_DIAGNOSTIC_TIMING_MIN_MS', 0)),
        'channel' => env('ORDERS_DIAGNOSTIC_TIMING_CHANNEL', 'orders_diagnostic'),
    ],

];

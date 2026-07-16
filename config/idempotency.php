<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Idempotency Key TTL
    |--------------------------------------------------------------------------
    |
    | How long stored idempotency responses remain valid before the key may
    | be reused for a new request.
    |
    */
    'ttl_hours' => (int) env('IDEMPOTENCY_TTL_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | Header Name
    |--------------------------------------------------------------------------
    */
    'header' => 'Idempotency-Key',
];

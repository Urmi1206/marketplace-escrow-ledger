<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Platform Fee Percentage
    |--------------------------------------------------------------------------
    |
    | Percentage of the captured payment amount retained by the platform
    | when escrow is released to the seller.
    |
    */
    'platform_fee_percent' => (float) env('PLATFORM_FEE_PERCENT', 5),
];

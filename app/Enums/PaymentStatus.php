<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case AUTHORIZED = 'authorized';
    case CAPTURED = 'captured';
    case RELEASED = 'released';
    case VOIDED = 'voided';
    case REFUNDED = 'refunded';
    case PARTIALLY_REFUNDED = 'partially_refunded';
    case FAILED = 'failed';
    case REVERSED = 'reversed';
    case EXPIRED = 'expired';
}

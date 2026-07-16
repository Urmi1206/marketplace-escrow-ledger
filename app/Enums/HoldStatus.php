<?php

declare(strict_types=1);

namespace App\Enums;

enum HoldStatus: string
{
    case ACTIVE = 'active';
    case CAPTURED = 'captured';
    case VOIDED = 'voided';
    case EXPIRED = 'expired';
}

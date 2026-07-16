<?php

declare(strict_types=1);

namespace App\Enums;

enum AccountType: string
{
    case WALLET = 'wallet';
    case ESCROW = 'escrow';
    case PLATFORM_FEE = 'platform_fee';
    case WORLD = 'world';
}

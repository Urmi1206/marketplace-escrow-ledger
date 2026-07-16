<?php

declare(strict_types=1);

namespace App\Enums;

enum TransactionStatus: string
{
    case PENDING = 'pending';
    case POSTED = 'posted';
    case REVERSED = 'reversed';
    case FAILED = 'failed';
}

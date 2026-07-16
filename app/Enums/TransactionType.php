<?php

declare(strict_types=1);

namespace App\Enums;

enum TransactionType: string
{
    case DEPOSIT = 'deposit';
    case WITHDRAW = 'withdraw';
    case TRANSFER = 'transfer';
    case ESCROW = 'escrow';
    case RELEASE = 'release';
    case REFUND = 'refund';
    case REVERSAL = 'reversal';
}

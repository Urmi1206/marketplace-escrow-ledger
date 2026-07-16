<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class TransferResult
{
    public function __construct(
        public string $transactionReference,
        public Money $senderBalance,
        public Money $recipientBalance,
        public Money $availableBalance,
    ) {}
}

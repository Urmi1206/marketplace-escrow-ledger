<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class WithdrawResult
{
    public function __construct(
        public string $transactionReference,
        public Money $ledgerBalance,
        public Money $availableBalance,
    ) {}
}

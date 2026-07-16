<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class WalletBalances
{
    public function __construct(
        public Money $ledgerBalance,
        public Money $heldBalance,
        public Money $availableBalance,
        public int $activeHoldCount,
    ) {}
}

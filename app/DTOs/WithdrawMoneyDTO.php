<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class WithdrawMoneyDTO
{
    public function __construct(
        public int $walletId,
        public Money $money,
    ) {}
}

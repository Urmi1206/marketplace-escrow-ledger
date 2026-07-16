<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class TransferMoneyDTO
{
    public function __construct(
        public int $senderWalletId,
        public int $receiverWalletId,
        public Money $money,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class AuthorizePaymentDTO
{
    public function __construct(
        public int $buyerWalletId,
        public int $sellerWalletId,
        public Money $money,
        public Money $fee,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class AuthorizePaymentResult
{
    public function __construct(
        public string $paymentReference,
        public string $holdReference,
        public Money $ledgerBalance,
        public Money $heldBalance,
        public Money $availableBalance,
    ) {}
}

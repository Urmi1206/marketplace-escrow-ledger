<?php

declare(strict_types=1);

namespace App\DTOs;

use App\ValueObjects\Money;

final readonly class RefundPaymentDTO
{
    public function __construct(
        public int $paymentId,
        public Money $money,
    ) {}
}

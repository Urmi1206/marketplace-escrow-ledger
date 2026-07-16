<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\PaymentStatus;
use App\ValueObjects\Money;

final readonly class VoidAuthorizationResult
{
    public function __construct(
        public string $paymentReference,
        public PaymentStatus $paymentStatus,
        public Money $heldBalance,
        public Money $availableBalance,
    ) {}
}

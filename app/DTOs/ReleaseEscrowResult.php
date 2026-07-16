<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\PaymentStatus;

final readonly class ReleaseEscrowResult
{
    public function __construct(
        public string $paymentReference,
        public int $sellerAmount,
        public int $platformFee,
        public string $transactionReference,
        public PaymentStatus $paymentStatus,
    ) {}
}

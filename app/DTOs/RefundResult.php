<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\PaymentStatus;

final readonly class RefundResult
{
    public function __construct(
        public string $paymentReference,
        public int $refundAmount,
        public int $remainingRefundable,
        public PaymentStatus $paymentStatus,
    ) {}
}

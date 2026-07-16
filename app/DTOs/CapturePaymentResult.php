<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\PaymentStatus;
use App\ValueObjects\Money;

final readonly class CapturePaymentResult
{
    public function __construct(
        public string $paymentReference,
        public string $transactionReference,
        public PaymentStatus $paymentStatus,
        public Money $ledgerBalance,
        public Money $availableBalance,
    ) {}
}

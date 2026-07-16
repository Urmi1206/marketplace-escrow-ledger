<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class CapturePaymentDTO
{
    public function __construct(
        public int $paymentId,
    ) {}
}

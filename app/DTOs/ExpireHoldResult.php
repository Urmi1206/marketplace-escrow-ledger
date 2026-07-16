<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class ExpireHoldResult
{
    public function __construct(
        public bool $holdExpired,
        public bool $paymentExpired,
    ) {}

    public static function skipped(): self
    {
        return new self(holdExpired: false, paymentExpired: false);
    }
}

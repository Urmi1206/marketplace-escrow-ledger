<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class ExpireHoldsResult
{
    public function __construct(
        public int $expiredHolds,
        public int $expiredPayments,
    ) {}
}

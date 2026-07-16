<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class ReverseTransactionDTO
{
    public function __construct(
        public int $transactionId,
    ) {}
}

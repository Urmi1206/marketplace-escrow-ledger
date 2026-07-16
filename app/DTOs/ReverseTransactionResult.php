<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\TransactionStatus;

final readonly class ReverseTransactionResult
{
    public function __construct(
        public string $originalTransaction,
        public string $reversalTransaction,
        public TransactionStatus $status,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\DTOs;

use Illuminate\Support\Carbon;

final readonly class StatementLineDTO
{
    public function __construct(
        public string $reference,
        public string $type,
        public ?string $description,
        public int $amount,
        public int $runningBalance,
        public Carbon $createdAt,
    ) {}
}

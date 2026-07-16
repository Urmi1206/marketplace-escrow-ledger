<?php

declare(strict_types=1);

namespace App\DTOs;

use Illuminate\Support\Carbon;

final readonly class DashboardActivityItem
{
    public function __construct(
        public string $reference,
        public string $type,
        public string $status,
        public int $amount,
        public string $formattedAmount,
        public Carbon $createdAt,
    ) {}
}

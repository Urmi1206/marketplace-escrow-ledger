<?php

declare(strict_types=1);

namespace App\DTOs;

use Illuminate\Support\Carbon;

final readonly class StatementQueryDTO
{
    public function __construct(
        public Carbon $from,
        public Carbon $to,
        public int $perPage,
        public int $page,
    ) {}
}

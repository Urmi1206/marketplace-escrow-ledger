<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class VoidAuthorizationDTO
{
    public function __construct(
        public int $paymentId,
    ) {}
}

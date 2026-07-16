<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class AuditContext
{
    public function __construct(
        public string $requestId,
        public string $traceId,
        public ?string $ipAddress,
        public ?string $userAgent,
    ) {}
}

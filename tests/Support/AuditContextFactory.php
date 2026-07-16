<?php

declare(strict_types=1);

namespace Tests\Support;

use App\DTOs\AuditContext;
use Illuminate\Support\Str;

final class AuditContextFactory
{
    public static function make(
        ?string $requestId = null,
        ?string $traceId = null,
        ?string $ipAddress = '127.0.0.1',
        ?string $userAgent = 'phpunit-concurrency',
    ): AuditContext {
        return new AuditContext(
            requestId: $requestId ?? (string) Str::uuid(),
            traceId: $traceId ?? (string) Str::uuid(),
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }
}

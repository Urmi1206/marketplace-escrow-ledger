<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\IdempotencyOutcome;

final readonly class IdempotencyResult
{
    /**
     * @param  array<string, mixed>|null  $responseBody
     */
    private function __construct(
        public IdempotencyOutcome $outcome,
        public ?int $statusCode = null,
        public ?array $responseBody = null,
        public ?string $message = null,
    ) {}

    public static function proceed(): self
    {
        return new self(IdempotencyOutcome::Proceed);
    }

    /**
     * @param  array<string, mixed>  $responseBody
     */
    public static function replay(int $statusCode, array $responseBody): self
    {
        return new self(
            outcome: IdempotencyOutcome::Replay,
            statusCode: $statusCode,
            responseBody: $responseBody,
        );
    }

    public static function conflict(string $message): self
    {
        return new self(
            outcome: IdempotencyOutcome::Conflict,
            message: $message,
        );
    }

    public function shouldProceed(): bool
    {
        return $this->outcome === IdempotencyOutcome::Proceed;
    }

    public function isReplay(): bool
    {
        return $this->outcome === IdempotencyOutcome::Replay;
    }

    public function isConflict(): bool
    {
        return $this->outcome === IdempotencyOutcome::Conflict;
    }
}

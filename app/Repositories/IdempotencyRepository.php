<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\IdempotencyKey;
use Illuminate\Support\Carbon;

final class IdempotencyRepository
{
    public function findForUpdate(int $userId, string $key): ?IdempotencyKey
    {
        /** @var IdempotencyKey|null $record */
        $record = IdempotencyKey::query()
            ->where('user_id', $userId)
            ->where('key', $key)
            ->lockForUpdate()
            ->first();

        return $record;
    }

    /**
     * @param  array<string, mixed>|null  $responseBody
     */
    public function create(
        int $userId,
        string $key,
        string $requestHash,
        Carbon $expiresAt,
        ?int $statusCode = null,
        ?array $responseBody = null,
    ): IdempotencyKey {
        /** @var IdempotencyKey $record */
        $record = IdempotencyKey::query()->create([
            'user_id' => $userId,
            'key' => $key,
            'request_hash' => $requestHash,
            'status_code' => $statusCode,
            'response_body' => $responseBody,
            'expires_at' => $expiresAt,
        ]);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $responseBody
     */
    public function markCompleted(IdempotencyKey $record, int $statusCode, array $responseBody): IdempotencyKey
    {
        $record->forceFill([
            'status_code' => $statusCode,
            'response_body' => $responseBody,
        ])->save();

        return $record;
    }

    public function delete(IdempotencyKey $record): void
    {
        $record->delete();
    }
}

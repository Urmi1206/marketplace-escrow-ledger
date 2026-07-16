<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\IdempotencyResult;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Repositories\IdempotencyRepository;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class IdempotencyService
{
    public function __construct(
        private readonly IdempotencyRepository $repository,
    ) {}

    public function extractKey(Request $request): ?string
    {
        $header = $this->headerName();
        $value = $request->headers->get($header);

        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function hashRequest(Request $request, User $user): string
    {
        /** @var array<string, mixed> $body */
        $body = $request->all();

        $payload = [
            'method' => strtoupper($request->method()),
            'route' => '/'.$request->path(),
            'user_id' => $user->id,
            'body' => $this->normalizeBody($body),
        ];

        return hash(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Claim the idempotency key or resolve a replay / conflict.
     */
    public function begin(int $userId, string $key, string $requestHash): IdempotencyResult
    {
        return DB::transaction(function () use ($userId, $key, $requestHash): IdempotencyResult {
            $record = $this->repository->findForUpdate($userId, $key);

            if ($record !== null && $record->isExpired()) {
                $this->repository->delete($record);
                $record = null;
            }

            if ($record === null) {
                try {
                    $this->repository->create(
                        userId: $userId,
                        key: $key,
                        requestHash: $requestHash,
                        expiresAt: now()->addHours($this->ttlHours()),
                    );
                } catch (QueryException $exception) {
                    if (! $this->isUniqueConstraintViolation($exception)) {
                        throw $exception;
                    }

                    $record = $this->repository->findForUpdate($userId, $key);

                    if ($record === null) {
                        throw $exception;
                    }

                    return $this->resolveExistingRecord($record, $requestHash);
                }

                return IdempotencyResult::proceed();
            }

            return $this->resolveExistingRecord($record, $requestHash);
        });
    }

    /**
     * Persist the completed response for future replays.
     *
     * @param  array<string, mixed>  $responseBody
     */
    public function complete(int $userId, string $key, int $statusCode, array $responseBody): void
    {
        DB::transaction(function () use ($userId, $key, $statusCode, $responseBody): void {
            $record = $this->repository->findForUpdate($userId, $key);

            if ($record === null || $record->isExpired()) {
                return;
            }

            $this->repository->markCompleted($record, $statusCode, $responseBody);
        });
    }

    /**
     * Release an incomplete claim so the client may retry after a failure.
     */
    public function release(int $userId, string $key): void
    {
        DB::transaction(function () use ($userId, $key): void {
            $record = $this->repository->findForUpdate($userId, $key);

            if ($record === null) {
                return;
            }

            if (! $record->isCompleted()) {
                $this->repository->delete($record);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeJsonResponse(JsonResponse $response): array
    {
        $content = $response->getContent();

        if ($content === false || $content === '') {
            return [];
        }

        $decoded = json_decode($content, true);

        if (! is_array($decoded)) {
            return ['_raw' => $content];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function toJsonResponse(IdempotencyResult $result): JsonResponse
    {
        if ($result->isReplay()) {
            return response()->json(
                $result->responseBody ?? [],
                $result->statusCode ?? Response::HTTP_OK,
            );
        }

        return response()->json([
            'success' => false,
            'message' => $result->message ?? 'Idempotency conflict.',
            'errors' => (object) [],
        ], Response::HTTP_CONFLICT);
    }

    private function resolveExistingRecord(
        IdempotencyKey $record,
        string $requestHash,
    ): IdempotencyResult {
        if ($record->request_hash !== $requestHash) {
            return IdempotencyResult::conflict(
                'Idempotency key already used with different request.',
            );
        }

        if ($record->isCompleted()) {
            /** @var array<string, mixed> $body */
            $body = $record->response_body ?? [];

            return IdempotencyResult::replay(
                statusCode: (int) $record->status_code,
                responseBody: $body,
            );
        }

        return IdempotencyResult::conflict(
            'Idempotency request is already in progress.',
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function normalizeBody(array $body): array
    {
        ksort($body);

        foreach ($body as $key => $value) {
            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $body[$key] = $this->normalizeBody($value);
            }
        }

        return $body;
    }

    private function ttlHours(): int
    {
        $ttl = config('idempotency.ttl_hours', 24);

        if (is_int($ttl)) {
            return max(1, $ttl);
        }

        if (is_string($ttl) && is_numeric($ttl)) {
            return max(1, (int) $ttl);
        }

        return 24;
    }

    private function headerName(): string
    {
        $header = config('idempotency.header', 'Idempotency-Key');

        if (is_string($header) && $header !== '') {
            return $header;
        }

        return 'Idempotency-Key';
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $errorCode = $exception->errorInfo[1] ?? null;

        // MySQL duplicate entry
        if ($errorCode === 1062) {
            return true;
        }

        return str_contains(strtolower($exception->getMessage()), 'unique');
    }
}

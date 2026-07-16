<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

final class ApiResponse
{
    /**
     * @param  array<string, mixed>|list<mixed>|JsonResource|null  $data
     */
    public static function success(string $message, array|JsonResource|null $data = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => self::normalizeData($data),
        ], $status);
    }

    /**
     * @param  array<string, mixed>|list<string>|null  $errors
     */
    public static function error(string $message, ?array $errors = null, int $status = 400): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors ?? (object) [],
        ], $status);
    }

    /**
     * @param  array<string, mixed>|list<mixed>|JsonResource|null  $data
     * @return array<string, mixed>|list<mixed>|null
     */
    private static function normalizeData(array|JsonResource|null $data): ?array
    {
        if ($data instanceof JsonResource) {
            /** @var array<string, mixed>|list<mixed> $resolved */
            $resolved = $data->resolve();

            return $resolved;
        }

        if ($data === null) {
            return null;
        }

        $normalized = [];

        foreach ($data as $key => $value) {
            $normalized[$key] = $value instanceof JsonResource
                ? $value->resolve()
                : $value;
        }

        /** @var array<string, mixed>|list<mixed> $normalized */
        return $normalized;
    }
}

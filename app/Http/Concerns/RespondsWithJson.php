<?php

declare(strict_types=1);

namespace App\Http\Concerns;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

trait RespondsWithJson
{
    /**
     * @param  array<string, mixed>|list<mixed>|JsonResource|null  $data
     */
    protected function successResponse(string $message, array|JsonResource|null $data = null, int $status = 200): JsonResponse
    {
        return ApiResponse::success($message, $data, $status);
    }

    /**
     * @param  array<string, mixed>|list<string>|null  $errors
     */
    protected function errorResponse(string $message, ?array $errors = null, int $status = 400): JsonResponse
    {
        return ApiResponse::error($message, $errors, $status);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\IdempotencyService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class IdempotencyMiddleware
{
    public function __construct(
        private readonly IdempotencyService $idempotencyService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isMutatingMethod($request->method())) {
            return $this->toResponse($next($request));
        }

        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::error('Unauthenticated.', null, Response::HTTP_UNAUTHORIZED);
        }

        $key = $this->idempotencyService->extractKey($request);

        if ($key === null) {
            return ApiResponse::error(
                'The Idempotency-Key header is required.',
                ['Idempotency-Key' => ['The Idempotency-Key header is required.']],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (strlen($key) > 255) {
            return ApiResponse::error(
                'The Idempotency-Key header may not be greater than 255 characters.',
                ['Idempotency-Key' => ['The Idempotency-Key header may not be greater than 255 characters.']],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $requestHash = $this->idempotencyService->hashRequest($request, $user);
        $result = $this->idempotencyService->begin($user->id, $key, $requestHash);

        if (! $result->shouldProceed()) {
            return $this->idempotencyService->toJsonResponse($result);
        }

        try {
            $response = $this->toResponse($next($request));
        } catch (Throwable $exception) {
            $this->idempotencyService->release($user->id, $key);

            throw $exception;
        }

        if ($response instanceof JsonResponse) {
            $this->idempotencyService->complete(
                userId: $user->id,
                key: $key,
                statusCode: $response->getStatusCode(),
                responseBody: $this->idempotencyService->decodeJsonResponse($response),
            );
        } else {
            $this->idempotencyService->release($user->id, $key);
        }

        return $response;
    }

    private function isMutatingMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    private function toResponse(mixed $response): Response
    {
        if (! $response instanceof Response) {
            throw new \RuntimeException('Expected HTTP response from downstream middleware.');
        }

        return $response;
    }
}

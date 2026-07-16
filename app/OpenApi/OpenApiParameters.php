<?php

declare(strict_types=1);

namespace App\OpenApi;

use OpenApi\Attributes as OA;

/**
 * Reusable OpenAPI parameter components (must not share a class with Schema annotations).
 */
#[OA\Parameter(
    parameter: 'IdempotencyKey',
    name: 'Idempotency-Key',
    description: 'Required unique key for safe retries of mutating requests.',
    in: 'header',
    required: true,
    schema: new OA\Schema(type: 'string', example: '9f3c2a1e-7b4d-4e6a-9c1f-2d8e0b5a4c31'),
)]
#[OA\Parameter(
    parameter: 'XRequestId',
    name: 'X-Request-Id',
    description: 'Optional client request correlation id (defaults to a new UUID).',
    in: 'header',
    required: false,
    schema: new OA\Schema(type: 'string', format: 'uuid'),
)]
#[OA\Parameter(
    parameter: 'XTraceId',
    name: 'X-Trace-Id',
    description: 'Optional distributed trace id (defaults to a new UUID).',
    in: 'header',
    required: false,
    schema: new OA\Schema(type: 'string', format: 'uuid'),
)]
#[OA\Parameter(
    parameter: 'PaymentId',
    name: 'payment',
    description: 'Payment ID (numeric route parameter).',
    in: 'path',
    required: true,
    schema: new OA\Schema(type: 'integer', example: 1),
)]
#[OA\Parameter(
    parameter: 'TransactionId',
    name: 'transaction',
    description: 'Ledger transaction ID (numeric route parameter).',
    in: 'path',
    required: true,
    schema: new OA\Schema(type: 'integer', example: 1),
)]
final class OpenApiParameters {}

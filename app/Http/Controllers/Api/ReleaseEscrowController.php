<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\ReleaseEscrowDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\ReleaseEscrowRequest;
use App\Http\Resources\ReleaseEscrowResource;
use App\Models\User;
use App\Services\ReleaseEscrowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class ReleaseEscrowController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly ReleaseEscrowService $releaseEscrowService,
    ) {}

    #[OA\Post(
        path: '/payments/{payment}/release',
        operationId: 'paymentsRelease',
        summary: 'Release escrow to seller',
        description: 'Releases a CAPTURED payment from escrow to the seller (minus platform fee). Buyer or seller. Requires Idempotency-Key. Empty JSON body.',
        security: [['sanctum' => []]],
        tags: ['Release'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PaymentId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Escrow released',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/ReleaseEscrowResponse',
                    example: [
                        'success' => true,
                        'message' => 'Escrow released successfully',
                        'data' => [
                            'payment_reference' => '7c9e6679-7425-40de-944b-e07fc1f90ae7',
                            'seller_amount' => 47500,
                            'platform_fee' => 2500,
                            'transaction_reference' => 'c3d4e5f6-a7b8-9012-cdef-123456789012',
                            'payment_status' => 'released',
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Not participant / invalid status', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(ReleaseEscrowRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $payment = $request->payment();

        $result = $this->releaseEscrowService->release(
            actor: $user,
            dto: new ReleaseEscrowDTO(
                paymentId: $payment->id,
            ),
            auditContext: new AuditContext(
                requestId: $request->header('X-Request-Id') ?? (string) Str::uuid(),
                traceId: $request->header('X-Trace-Id') ?? (string) Str::uuid(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ),
        );

        return $this->successResponse(
            'Escrow released successfully',
            new ReleaseEscrowResource($result),
        );
    }
}

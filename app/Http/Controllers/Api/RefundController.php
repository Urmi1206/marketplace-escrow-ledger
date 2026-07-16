<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\RefundPaymentDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\RefundRequest;
use App\Http\Resources\RefundResource;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class RefundController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly RefundService $refundService,
    ) {}

    #[OA\Post(
        path: '/payments/{payment}/refund',
        operationId: 'paymentsRefund',
        summary: 'Refund payment',
        description: 'Refunds all or part of a CAPTURED or PARTIALLY_REFUNDED payment. Buyer or seller. Requires Idempotency-Key.',
        security: [['sanctum' => []]],
        tags: ['Refund'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PaymentId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/RefundRequest'),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Refund completed',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/RefundResponse',
                    example: [
                        'success' => true,
                        'message' => 'Refund completed',
                        'data' => [
                            'payment_reference' => '7c9e6679-7425-40de-944b-e07fc1f90ae7',
                            'refund_amount' => 10000,
                            'remaining_refundable' => 40000,
                            'payment_status' => 'partially_refunded',
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Invalid status / amount exceeds remaining', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(RefundRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $payment = $request->payment();

        $result = $this->refundService->refund(
            actor: $user,
            dto: new RefundPaymentDTO(
                paymentId: $payment->id,
                money: $request->money(),
            ),
            auditContext: new AuditContext(
                requestId: $request->header('X-Request-Id') ?? (string) Str::uuid(),
                traceId: $request->header('X-Trace-Id') ?? (string) Str::uuid(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ),
        );

        return $this->successResponse(
            'Refund completed',
            new RefundResource($result),
        );
    }
}

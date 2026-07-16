<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\VoidAuthorizationDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\VoidAuthorizationRequest;
use App\Http\Resources\VoidAuthorizationResource;
use App\Models\User;
use App\Services\VoidAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class VoidAuthorizationController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly VoidAuthorizationService $voidAuthorizationService,
    ) {}

    #[OA\Post(
        path: '/payments/{payment}/void',
        operationId: 'paymentsVoid',
        summary: 'Void authorization',
        description: 'Voids an AUTHORIZED payment and releases the ACTIVE hold. Buyer only. Requires Idempotency-Key. Empty JSON body.',
        security: [['sanctum' => []]],
        tags: ['Void'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PaymentId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Authorization voided',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/VoidAuthorizationResponse',
                    example: [
                        'success' => true,
                        'message' => 'Authorization voided successfully',
                        'data' => [
                            'payment_reference' => '7c9e6679-7425-40de-944b-e07fc1f90ae7',
                            'payment_status' => 'voided',
                            'held_balance' => 0,
                            'available_balance' => 100000,
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Not buyer / invalid status', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(VoidAuthorizationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $payment = $request->payment();

        $result = $this->voidAuthorizationService->void(
            buyer: $user,
            dto: new VoidAuthorizationDTO(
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
            'Authorization voided successfully',
            new VoidAuthorizationResource($result),
        );
    }
}

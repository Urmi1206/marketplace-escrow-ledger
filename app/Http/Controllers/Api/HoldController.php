<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\AuthorizePaymentDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\AuthorizePaymentRequest;
use App\Http\Resources\AuthorizePaymentResource;
use App\Models\User;
use App\Services\HoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class HoldController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly HoldService $holdService,
    ) {}

    #[OA\Post(
        path: '/payments/authorize',
        operationId: 'paymentsAuthorize',
        summary: 'Authorize payment (place hold)',
        description: 'Creates an AUTHORIZED payment and ACTIVE hold against the buyer available balance. No ledger movement until capture. Requires Idempotency-Key.',
        security: [['sanctum' => []]],
        tags: ['Authorize'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/AuthorizePaymentRequest'),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Payment authorized',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/AuthorizePaymentResponse',
                    example: [
                        'success' => true,
                        'message' => 'Payment authorized',
                        'data' => [
                            'payment_reference' => '7c9e6679-7425-40de-944b-e07fc1f90ae7',
                            'hold_reference' => '12',
                            'ledger_balance' => 100000,
                            'held_balance' => 50000,
                            'available_balance' => 50000,
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Validation / insufficient available balance', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function authorizePayment(AuthorizePaymentRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $buyerWallet = $request->buyerWallet();

        $result = $this->holdService->authorize(
            buyer: $user,
            dto: new AuthorizePaymentDTO(
                buyerWalletId: $buyerWallet->id,
                sellerWalletId: $request->sellerWalletId(),
                money: $request->money(),
                fee: $request->fee(),
            ),
            auditContext: new AuditContext(
                requestId: $request->header('X-Request-Id') ?? (string) Str::uuid(),
                traceId: $request->header('X-Trace-Id') ?? (string) Str::uuid(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ),
            expiresInMinutes: $request->expiresInMinutes(),
        );

        return $this->successResponse(
            'Payment authorized',
            new AuthorizePaymentResource($result),
        );
    }
}

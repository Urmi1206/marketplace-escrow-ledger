<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\ReverseTransactionDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\ReverseTransactionRequest;
use App\Http\Resources\ReverseTransactionResource;
use App\Models\User;
use App\Services\ReversalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class ReversalController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly ReversalService $reversalService,
    ) {}

    #[OA\Post(
        path: '/ledger/transactions/{transaction}/reverse',
        operationId: 'ledgerReverse',
        summary: 'Reverse ledger transaction',
        description: 'Creates a reversing double-entry for a POSTED ledger transaction. Requires Idempotency-Key. Empty JSON body.',
        security: [['sanctum' => []]],
        tags: ['Reversal'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/TransactionId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Transaction reversed',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/ReverseTransactionResponse',
                    example: [
                        'success' => true,
                        'message' => 'Transaction reversed successfully',
                        'data' => [
                            'original_transaction' => 'd3b07384-d113-4ec6-a5d7-fc2e87900b87',
                            'reversal_transaction' => 'f1e2d3c4-b5a6-9780-1234-567890abcdef',
                            'status' => 'reversed',
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Not posted / already reversed', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(ReverseTransactionRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $transaction = $request->transaction();

        $result = $this->reversalService->reverse(
            actor: $user,
            dto: new ReverseTransactionDTO(
                transactionId: $transaction->id,
            ),
            auditContext: new AuditContext(
                requestId: $request->header('X-Request-Id') ?? (string) Str::uuid(),
                traceId: $request->header('X-Trace-Id') ?? (string) Str::uuid(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ),
        );

        return $this->successResponse(
            'Transaction reversed successfully',
            new ReverseTransactionResource($result),
        );
    }
}

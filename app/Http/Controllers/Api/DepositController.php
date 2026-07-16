<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\DepositMoneyDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\DepositRequest;
use App\Http\Resources\DepositResource;
use App\Models\User;
use App\Services\DepositService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class DepositController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly DepositService $depositService,
    ) {}

    #[OA\Post(
        path: '/wallet/deposit',
        operationId: 'walletDeposit',
        summary: 'Deposit funds',
        description: 'Credits the authenticated user wallet via double-entry ledger posting. Requires Idempotency-Key.',
        security: [['sanctum' => []]],
        tags: ['Deposit', 'Wallet'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/MoneyRequest'),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Deposit successful',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/DepositWithdrawResponse',
                    example: [
                        'success' => true,
                        'message' => 'Deposit successful',
                        'data' => [
                            'transaction_reference' => 'd3b07384-d113-4ec6-a5d7-fc2e87900b87',
                            'ledger_balance' => 100000,
                            'available_balance' => 100000,
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Validation / business rule error', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(DepositRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $wallet = $request->wallet();

        $result = $this->depositService->deposit(
            user: $user,
            dto: new DepositMoneyDTO(
                walletId: $wallet->id,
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
            'Deposit successful',
            new DepositResource($result),
        );
    }
}

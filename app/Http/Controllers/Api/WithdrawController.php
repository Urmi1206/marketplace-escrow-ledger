<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\WithdrawMoneyDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\WithdrawRequest;
use App\Http\Resources\WithdrawResource;
use App\Models\User;
use App\Services\WithdrawService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class WithdrawController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly WithdrawService $withdrawService,
    ) {}

    #[OA\Post(
        path: '/wallet/withdraw',
        operationId: 'walletWithdraw',
        summary: 'Withdraw funds',
        description: 'Debits the authenticated user wallet via double-entry ledger posting. Requires Idempotency-Key. Fails if available balance is insufficient.',
        security: [['sanctum' => []]],
        tags: ['Withdraw', 'Wallet'],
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
                description: 'Withdrawal successful',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/DepositWithdrawResponse',
                    example: [
                        'success' => true,
                        'message' => 'Withdrawal successful',
                        'data' => [
                            'transaction_reference' => 'e4c18495-e224-5fd7-b6e8-0d3f98011c98',
                            'ledger_balance' => 90000,
                            'available_balance' => 90000,
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Validation / insufficient funds', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(WithdrawRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $wallet = $request->wallet();

        $result = $this->withdrawService->withdraw(
            user: $user,
            dto: new WithdrawMoneyDTO(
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
            'Withdrawal successful',
            new WithdrawResource($result),
        );
    }
}

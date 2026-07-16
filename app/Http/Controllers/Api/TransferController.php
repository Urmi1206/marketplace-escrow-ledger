<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\TransferMoneyDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\TransferRequest;
use App\Http\Resources\TransferResource;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class TransferController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly TransferService $transferService,
    ) {}

    #[OA\Post(
        path: '/wallet/transfer',
        operationId: 'walletTransfer',
        summary: 'Transfer funds',
        description: 'Moves funds from the authenticated user wallet to another user wallet (same currency). Requires Idempotency-Key.',
        security: [['sanctum' => []]],
        tags: ['Transfer', 'Wallet'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/TransferRequest'),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Transfer completed',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/TransferResponse',
                    example: [
                        'success' => true,
                        'message' => 'Transfer completed successfully',
                        'data' => [
                            'transaction_reference' => 'a1b2c3d4-e5f6-7890-abcd-ef1234567890',
                            'sender_balance' => 85000,
                            'recipient_balance' => 15000,
                            'available_balance' => 85000,
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Validation / business rule error', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(TransferRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $senderWallet = $request->senderWallet();
        $recipientWallet = $request->recipientWallet();

        $result = $this->transferService->transfer(
            sender: $user,
            recipientUserId: $request->recipientId(),
            dto: new TransferMoneyDTO(
                senderWalletId: $senderWallet->id,
                receiverWalletId: $recipientWallet->id,
                money: $request->money(),
            ),
            auditContext: new AuditContext(
                requestId: $request->header('X-Request-Id') ?? (string) Str::uuid(),
                traceId: $request->header('X-Trace-Id') ?? (string) Str::uuid(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            ),
            description: $request->description(),
        );

        return $this->successResponse(
            'Transfer completed successfully',
            new TransferResource($result),
        );
    }
}

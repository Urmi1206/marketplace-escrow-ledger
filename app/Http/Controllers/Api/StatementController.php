<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\StatementRequest;
use App\Http\Resources\StatementResource;
use App\Models\User;
use App\Services\StatementService;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

final class StatementController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly StatementService $statementService,
    ) {}

    #[OA\Get(
        path: '/wallet/statement',
        operationId: 'walletStatement',
        summary: 'Wallet statement',
        description: 'Returns a paginated statement for the authenticated user wallet over a date range, including opening/closing/held/available balances and running balance per line.',
        security: [['sanctum' => []]],
        tags: ['Statement', 'Wallet'],
        parameters: [
            new OA\Parameter(
                name: 'from',
                description: 'Inclusive start date (YYYY-MM-DD). Parsed as start of day.',
                in: 'query',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date', example: '2026-07-01'),
            ),
            new OA\Parameter(
                name: 'to',
                description: 'Inclusive end date (YYYY-MM-DD), must be on or after from. Parsed as end of day.',
                in: 'query',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'date', example: '2026-07-16'),
            ),
            new OA\Parameter(
                name: 'per_page',
                description: 'Page size (1–100). Defaults to 15.',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, example: 15),
            ),
            new OA\Parameter(
                name: 'page',
                description: 'Page number. Defaults to 1.',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, example: 1),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Statement retrieved',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/StatementResponse',
                    example: [
                        'success' => true,
                        'message' => 'Wallet statement retrieved successfully',
                        'data' => [
                            'opening_balance' => 0,
                            'closing_balance' => 40000,
                            'held_balance' => 0,
                            'available_balance' => 40000,
                            'transactions' => [
                                [
                                    'reference' => 'd3b07384-d113-4ec6-a5d7-fc2e87900b87',
                                    'type' => 'deposit',
                                    'description' => 'Wallet deposit',
                                    'amount' => 100000,
                                    'running_balance' => 100000,
                                    'created_at' => '2026-07-10T10:00:00+00:00',
                                ],
                            ],
                            'meta' => [
                                'current_page' => 1,
                                'per_page' => 15,
                                'total' => 1,
                                'last_page' => 1,
                                'from' => 1,
                                'to' => 1,
                            ],
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function show(StatementRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $result = $this->statementService->generate(
            user: $user,
            query: $request->statementQuery(),
        );

        return $this->successResponse(
            'Wallet statement retrieved successfully',
            new StatementResource($result),
        );
    }
}

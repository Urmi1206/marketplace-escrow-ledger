<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\AuditContext;
use App\DTOs\CapturePaymentDTO;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\CapturePaymentRequest;
use App\Http\Resources\CapturePaymentResource;
use App\Models\User;
use App\Services\CapturePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

final class CapturePaymentController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly CapturePaymentService $capturePaymentService,
    ) {}

    #[OA\Post(
        path: '/payments/{payment}/capture',
        operationId: 'paymentsCapture',
        summary: 'Capture authorized payment',
        description: 'Captures an AUTHORIZED payment into escrow (ledger movement). Buyer only. Requires Idempotency-Key. Empty JSON body.',
        security: [['sanctum' => []]],
        tags: ['Capture'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PaymentId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
            new OA\Parameter(ref: '#/components/parameters/XRequestId'),
            new OA\Parameter(ref: '#/components/parameters/XTraceId'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Payment captured',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/CapturePaymentResponse',
                    example: [
                        'success' => true,
                        'message' => 'Payment captured successfully',
                        'data' => [
                            'payment_reference' => '7c9e6679-7425-40de-944b-e07fc1f90ae7',
                            'transaction_reference' => 'b2c3d4e5-f6a7-8901-bcde-f12345678901',
                            'payment_status' => 'captured',
                            'ledger_balance' => 50000,
                            'available_balance' => 50000,
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Not authorized / invalid status', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function store(CapturePaymentRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $payment = $request->payment();

        $result = $this->capturePaymentService->capture(
            buyer: $user,
            dto: new CapturePaymentDTO(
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
            'Payment captured successfully',
            new CapturePaymentResource($result),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

final class AuthController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly AuthService $authService,
    ) {}

    #[OA\Post(
        path: '/register',
        operationId: 'authRegister',
        summary: 'Register a new user',
        description: 'Creates a user, wallet, ledger account, and returns a Sanctum token.',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/RegisterRequest'),
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Registration successful',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/AuthTokenResponse',
                    example: [
                        'success' => true,
                        'message' => 'Registration successful.',
                        'data' => [
                            'user' => [
                                'id' => 1,
                                'name' => 'Buyer User',
                                'email' => 'buyer@example.com',
                                'wallet' => [
                                    'id' => 1,
                                    'currency' => 'USD',
                                    'cached_balance' => 0,
                                    'status' => 'active',
                                    'created_at' => '2026-07-16T10:00:00+00:00',
                                    'updated_at' => '2026-07-16T10:00:00+00:00',
                                ],
                                'created_at' => '2026-07-16T10:00:00+00:00',
                                'updated_at' => '2026-07-16T10:00:00+00:00',
                            ],
                            'token' => '1|aBcDeFgHiJkLmNoPqRsTuVwXyZ',
                        ],
                    ],
                ),
            ),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->authService->register($request->validatedCredentials());

        return $this->successResponse(
            'Registration successful.',
            [
                'user' => new UserResource($result['user']),
                'token' => $result['token'],
            ],
            201,
        );
    }

    #[OA\Post(
        path: '/login',
        operationId: 'authLogin',
        summary: 'Login',
        description: 'Authenticates credentials and issues a new Sanctum personal access token.',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/LoginRequest'),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Login successful',
                content: new OA\JsonContent(ref: '#/components/schemas/AuthTokenResponse'),
            ),
            new OA\Response(response: 401, description: 'Invalid credentials', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login($request->validatedCredentials());

        return $this->successResponse(
            'Login successful.',
            [
                'user' => new UserResource($result['user']),
                'token' => $result['token'],
            ],
        );
    }

    #[OA\Post(
        path: '/logout',
        operationId: 'authLogout',
        summary: 'Logout',
        description: 'Revokes the current Sanctum access token.',
        security: [['sanctum' => []]],
        tags: ['Authentication'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Logged out',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageOnlyResponse'),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->authService->logout($user);

        return $this->successResponse('Logged out successfully.', null);
    }

    #[OA\Get(
        path: '/me',
        operationId: 'authMe',
        summary: 'Current authenticated user',
        description: 'Returns the authenticated user including wallet (Wallet tag / profile balances).',
        security: [['sanctum' => []]],
        tags: ['Authentication', 'Wallet'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Authenticated user',
                content: new OA\JsonContent(ref: '#/components/schemas/MeResponse'),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated', content: new OA\JsonContent(ref: '#/components/schemas/ApiError')),
        ],
    )]
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('wallet');

        return $this->successResponse(
            'Authenticated user retrieved successfully.',
            new UserResource($user),
        );
    }
}

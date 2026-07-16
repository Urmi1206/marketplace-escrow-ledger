<?php

declare(strict_types=1);

namespace App\Support;

use OpenApi\Attributes as OA;

/**
 * OpenAPI root metadata: info, server, security, and tags.
 *
 * Component parameters and schemas live in separate classes so swagger-php
 * does not incorrectly nest Schema annotations into Parameter annotations.
 */
#[OA\Info(
    title: 'PayLedger Wallet API',
    version: '1.0.0',
    description: <<<'MD'
Double-entry wallet and payment platform API.

**Money** is always expressed in **minor units** (integer cents / paise).

**Authentication** uses Laravel Sanctum personal access tokens (`Authorization: Bearer {token}`).

**Idempotency**: mutating wallet and payment endpoints require an `Idempotency-Key` header (UUID recommended). Replay with the same key returns the original response.

**Reconciliation** is a read-only operational job (`php artisan ledger:reconcile`), not an HTTP endpoint. See the Reconciliation tag and `ReconciliationReport` schema.
MD
)]
#[OA\Server(url: '/api', description: 'Application API')]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum',
    description: 'Sanctum personal access token from POST /login or POST /register. Send as: Bearer {token}'
)]
#[OA\Tag(name: 'Authentication', description: 'Register, login, logout, and current user')]
#[OA\Tag(name: 'Wallet', description: 'Wallet balances via authenticated user profile and statement')]
#[OA\Tag(name: 'Deposit', description: 'Credit funds to the authenticated user wallet')]
#[OA\Tag(name: 'Withdraw', description: 'Debit funds from the authenticated user wallet')]
#[OA\Tag(name: 'Transfer', description: 'Move funds between user wallets')]
#[OA\Tag(name: 'Authorize', description: 'Place an ACTIVE hold (authorize payment) without ledger movement')]
#[OA\Tag(name: 'Capture', description: 'Capture an authorized payment into escrow')]
#[OA\Tag(name: 'Release', description: 'Release escrow to seller with platform fee')]
#[OA\Tag(name: 'Refund', description: 'Refund a captured or partially refunded payment')]
#[OA\Tag(name: 'Void', description: 'Void an authorization and release the hold')]
#[OA\Tag(name: 'Reversal', description: 'Reverse a posted ledger transaction')]
#[OA\Tag(name: 'Statement', description: 'Paginated wallet statement for a date range')]
#[OA\Tag(
    name: 'Reconciliation',
    description: <<<'MD'
Read-only ledger reconciliation (CLI).

Run: `php artisan ledger:reconcile`

Persists a JSON report matching the `ReconciliationReport` schema. Scheduled daily. No HTTP route by design.
MD
)]
final class Swagger {}

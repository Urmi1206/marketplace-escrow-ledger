<?php

declare(strict_types=1);

namespace App\OpenApi;

use OpenApi\Attributes as OA;

/**
 * Reusable OpenAPI component schemas matching API Resources and Form Requests.
 */
#[OA\Schema(
    schema: 'Currency',
    type: 'string',
    enum: ['USD', 'EUR', 'GBP', 'INR'],
    example: 'INR',
)]
#[OA\Schema(
    schema: 'WalletStatus',
    type: 'string',
    enum: ['active', 'suspended'],
    example: 'active',
)]
#[OA\Schema(
    schema: 'PaymentStatus',
    type: 'string',
    enum: [
        'authorized',
        'captured',
        'released',
        'voided',
        'refunded',
        'partially_refunded',
        'failed',
        'reversed',
        'expired',
    ],
    example: 'authorized',
)]
#[OA\Schema(
    schema: 'TransactionStatus',
    type: 'string',
    enum: ['pending', 'posted', 'reversed', 'failed'],
    example: 'posted',
)]
#[OA\Schema(
    schema: 'Wallet',
    type: 'object',
    required: ['id', 'currency', 'cached_balance', 'status'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'currency', ref: '#/components/schemas/Currency'),
        new OA\Property(property: 'cached_balance', type: 'integer', example: 100000, description: 'Cached ledger balance in minor units'),
        new OA\Property(property: 'status', ref: '#/components/schemas/WalletStatus'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true, example: '2026-07-16T10:00:00+00:00'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true, example: '2026-07-16T10:00:00+00:00'),
    ],
)]
#[OA\Schema(
    schema: 'User',
    type: 'object',
    required: ['id', 'name', 'email'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 'Buyer User'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'buyer@example.com'),
        new OA\Property(property: 'wallet', ref: '#/components/schemas/Wallet', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true, example: '2026-07-16T10:00:00+00:00'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true, example: '2026-07-16T10:00:00+00:00'),
    ],
)]
#[OA\Schema(
    schema: 'ApiError',
    type: 'object',
    required: ['success', 'message', 'errors'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'message', type: 'string', example: 'Validation failed.'),
        new OA\Property(
            property: 'errors',
            type: 'object',
            additionalProperties: new OA\AdditionalProperties(
                type: 'array',
                items: new OA\Items(type: 'string'),
            ),
            example: ['amount' => ['The amount field is required.']],
        ),
    ],
)]
#[OA\Schema(
    schema: 'RegisterRequest',
    type: 'object',
    required: ['name', 'email', 'password', 'password_confirmation'],
    properties: [
        new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Buyer User'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'buyer@example.com'),
        new OA\Property(property: 'password', type: 'string', format: 'password', example: 'password'),
        new OA\Property(property: 'password_confirmation', type: 'string', format: 'password', example: 'password'),
    ],
)]
#[OA\Schema(
    schema: 'LoginRequest',
    type: 'object',
    required: ['email', 'password'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'buyer@example.com'),
        new OA\Property(property: 'password', type: 'string', format: 'password', example: 'password'),
    ],
)]
#[OA\Schema(
    schema: 'AuthTokenData',
    type: 'object',
    required: ['user', 'token'],
    properties: [
        new OA\Property(property: 'user', ref: '#/components/schemas/User'),
        new OA\Property(property: 'token', type: 'string', example: '1|aBcDeFgHiJkLmNoPqRsTuVwXyZ'),
    ],
)]
#[OA\Schema(
    schema: 'AuthTokenResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Login successful.'),
        new OA\Property(property: 'data', ref: '#/components/schemas/AuthTokenData'),
    ],
)]
#[OA\Schema(
    schema: 'MeResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Authenticated user retrieved successfully.'),
        new OA\Property(property: 'data', ref: '#/components/schemas/User'),
    ],
)]
#[OA\Schema(
    schema: 'MessageOnlyResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Logged out successfully.'),
        new OA\Property(property: 'data', nullable: true, example: null),
    ],
)]
#[OA\Schema(
    schema: 'MoneyRequest',
    type: 'object',
    required: ['amount', 'currency'],
    properties: [
        new OA\Property(property: 'amount', type: 'integer', minimum: 1, example: 10000, description: 'Amount in minor units'),
        new OA\Property(property: 'currency', ref: '#/components/schemas/Currency'),
    ],
)]
#[OA\Schema(
    schema: 'DepositWithdrawData',
    type: 'object',
    required: ['transaction_reference', 'ledger_balance', 'available_balance'],
    properties: [
        new OA\Property(property: 'transaction_reference', type: 'string', format: 'uuid', example: 'd3b07384-d113-4ec6-a5d7-fc2e87900b87'),
        new OA\Property(property: 'ledger_balance', type: 'integer', example: 100000),
        new OA\Property(property: 'available_balance', type: 'integer', example: 100000),
    ],
)]
#[OA\Schema(
    schema: 'DepositWithdrawResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Deposit successful'),
        new OA\Property(property: 'data', ref: '#/components/schemas/DepositWithdrawData'),
    ],
)]
#[OA\Schema(
    schema: 'TransferRequest',
    type: 'object',
    required: ['recipient_id', 'amount', 'currency'],
    properties: [
        new OA\Property(property: 'recipient_id', type: 'integer', example: 2, description: 'Recipient user id (not self)'),
        new OA\Property(property: 'amount', type: 'integer', minimum: 1, example: 15000),
        new OA\Property(property: 'currency', ref: '#/components/schemas/Currency'),
        new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 255, example: 'Payment for invoice #42'),
    ],
)]
#[OA\Schema(
    schema: 'TransferData',
    type: 'object',
    required: ['transaction_reference', 'sender_balance', 'recipient_balance', 'available_balance'],
    properties: [
        new OA\Property(property: 'transaction_reference', type: 'string', format: 'uuid', example: 'a1b2c3d4-e5f6-7890-abcd-ef1234567890'),
        new OA\Property(property: 'sender_balance', type: 'integer', example: 85000),
        new OA\Property(property: 'recipient_balance', type: 'integer', example: 15000),
        new OA\Property(property: 'available_balance', type: 'integer', example: 85000, description: 'Sender available balance after transfer'),
    ],
)]
#[OA\Schema(
    schema: 'TransferResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Transfer completed successfully'),
        new OA\Property(property: 'data', ref: '#/components/schemas/TransferData'),
    ],
)]
#[OA\Schema(
    schema: 'AuthorizePaymentRequest',
    type: 'object',
    required: ['seller_wallet_id', 'amount', 'currency'],
    properties: [
        new OA\Property(property: 'seller_wallet_id', type: 'integer', example: 2),
        new OA\Property(property: 'amount', type: 'integer', minimum: 1, example: 50000),
        new OA\Property(property: 'currency', ref: '#/components/schemas/Currency'),
        new OA\Property(property: 'expires_in_minutes', type: 'integer', minimum: 1, maximum: 10080, example: 30, description: 'Defaults to 30'),
    ],
)]
#[OA\Schema(
    schema: 'AuthorizePaymentData',
    type: 'object',
    required: ['payment_reference', 'hold_reference', 'ledger_balance', 'held_balance', 'available_balance'],
    properties: [
        new OA\Property(property: 'payment_reference', type: 'string', format: 'uuid', example: 'pay-ref-uuid'),
        new OA\Property(property: 'hold_reference', type: 'string', example: '12', description: 'Hold primary key as string'),
        new OA\Property(property: 'ledger_balance', type: 'integer', example: 100000),
        new OA\Property(property: 'held_balance', type: 'integer', example: 50000),
        new OA\Property(property: 'available_balance', type: 'integer', example: 50000),
    ],
)]
#[OA\Schema(
    schema: 'AuthorizePaymentResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Payment authorized'),
        new OA\Property(property: 'data', ref: '#/components/schemas/AuthorizePaymentData'),
    ],
)]
#[OA\Schema(
    schema: 'CapturePaymentData',
    type: 'object',
    required: ['payment_reference', 'transaction_reference', 'payment_status', 'ledger_balance', 'available_balance'],
    properties: [
        new OA\Property(property: 'payment_reference', type: 'string', example: 'pay-ref-uuid'),
        new OA\Property(property: 'transaction_reference', type: 'string', format: 'uuid', example: 'escrow-tx-uuid'),
        new OA\Property(property: 'payment_status', ref: '#/components/schemas/PaymentStatus', example: 'captured'),
        new OA\Property(property: 'ledger_balance', type: 'integer', example: 50000),
        new OA\Property(property: 'available_balance', type: 'integer', example: 50000),
    ],
)]
#[OA\Schema(
    schema: 'CapturePaymentResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Payment captured'),
        new OA\Property(property: 'data', ref: '#/components/schemas/CapturePaymentData'),
    ],
)]
#[OA\Schema(
    schema: 'ReleaseEscrowData',
    type: 'object',
    required: ['payment_reference', 'seller_amount', 'platform_fee', 'transaction_reference', 'payment_status'],
    properties: [
        new OA\Property(property: 'payment_reference', type: 'string', example: 'pay-ref-uuid'),
        new OA\Property(property: 'seller_amount', type: 'integer', example: 47500),
        new OA\Property(property: 'platform_fee', type: 'integer', example: 2500),
        new OA\Property(property: 'transaction_reference', type: 'string', format: 'uuid', example: 'release-tx-uuid'),
        new OA\Property(property: 'payment_status', ref: '#/components/schemas/PaymentStatus', example: 'released'),
    ],
)]
#[OA\Schema(
    schema: 'ReleaseEscrowResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Escrow released'),
        new OA\Property(property: 'data', ref: '#/components/schemas/ReleaseEscrowData'),
    ],
)]
#[OA\Schema(
    schema: 'RefundRequest',
    type: 'object',
    required: ['amount'],
    properties: [
        new OA\Property(property: 'amount', type: 'integer', minimum: 1, example: 10000, description: 'Refund amount in minor units'),
    ],
)]
#[OA\Schema(
    schema: 'RefundData',
    type: 'object',
    required: ['payment_reference', 'refund_amount', 'remaining_refundable', 'payment_status'],
    properties: [
        new OA\Property(property: 'payment_reference', type: 'string', example: 'pay-ref-uuid'),
        new OA\Property(property: 'refund_amount', type: 'integer', example: 10000),
        new OA\Property(property: 'remaining_refundable', type: 'integer', example: 40000),
        new OA\Property(property: 'payment_status', ref: '#/components/schemas/PaymentStatus', example: 'partially_refunded'),
    ],
)]
#[OA\Schema(
    schema: 'RefundResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Refund completed'),
        new OA\Property(property: 'data', ref: '#/components/schemas/RefundData'),
    ],
)]
#[OA\Schema(
    schema: 'VoidAuthorizationData',
    type: 'object',
    required: ['payment_reference', 'payment_status', 'held_balance', 'available_balance'],
    properties: [
        new OA\Property(property: 'payment_reference', type: 'string', example: 'pay-ref-uuid'),
        new OA\Property(property: 'payment_status', ref: '#/components/schemas/PaymentStatus', example: 'voided'),
        new OA\Property(property: 'held_balance', type: 'integer', example: 0),
        new OA\Property(property: 'available_balance', type: 'integer', example: 100000),
    ],
)]
#[OA\Schema(
    schema: 'VoidAuthorizationResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Authorization voided'),
        new OA\Property(property: 'data', ref: '#/components/schemas/VoidAuthorizationData'),
    ],
)]
#[OA\Schema(
    schema: 'ReverseTransactionData',
    type: 'object',
    required: ['original_transaction', 'reversal_transaction', 'status'],
    properties: [
        new OA\Property(property: 'original_transaction', type: 'string', format: 'uuid', example: 'original-tx-uuid'),
        new OA\Property(property: 'reversal_transaction', type: 'string', format: 'uuid', example: 'reversal-tx-uuid'),
        new OA\Property(property: 'status', ref: '#/components/schemas/TransactionStatus', example: 'reversed'),
    ],
)]
#[OA\Schema(
    schema: 'ReverseTransactionResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Transaction reversed successfully'),
        new OA\Property(property: 'data', ref: '#/components/schemas/ReverseTransactionData'),
    ],
)]
#[OA\Schema(
    schema: 'StatementLine',
    type: 'object',
    required: ['reference', 'type', 'amount', 'running_balance', 'created_at'],
    properties: [
        new OA\Property(property: 'reference', type: 'string', example: 'd3b07384-d113-4ec6-a5d7-fc2e87900b87'),
        new OA\Property(property: 'type', type: 'string', example: 'deposit'),
        new OA\Property(property: 'description', type: 'string', nullable: true, example: 'Wallet deposit'),
        new OA\Property(property: 'amount', type: 'integer', example: 10000, description: 'Signed amount for the wallet (debit +, credit -)'),
        new OA\Property(property: 'running_balance', type: 'integer', example: 10000),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', example: '2026-07-16T10:00:00+00:00'),
    ],
)]
#[OA\Schema(
    schema: 'StatementPagination',
    type: 'object',
    required: ['current_page', 'per_page', 'total', 'last_page'],
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', example: 1),
        new OA\Property(property: 'per_page', type: 'integer', example: 15),
        new OA\Property(property: 'total', type: 'integer', example: 2),
        new OA\Property(property: 'last_page', type: 'integer', example: 1),
        new OA\Property(property: 'from', type: 'integer', nullable: true, example: 1),
        new OA\Property(property: 'to', type: 'integer', nullable: true, example: 2),
    ],
)]
#[OA\Schema(
    schema: 'StatementData',
    type: 'object',
    required: ['opening_balance', 'closing_balance', 'held_balance', 'available_balance', 'transactions', 'meta'],
    properties: [
        new OA\Property(property: 'opening_balance', type: 'integer', example: 0),
        new OA\Property(property: 'closing_balance', type: 'integer', example: 40000),
        new OA\Property(property: 'held_balance', type: 'integer', example: 0),
        new OA\Property(property: 'available_balance', type: 'integer', example: 40000),
        new OA\Property(property: 'transactions', type: 'array', items: new OA\Items(ref: '#/components/schemas/StatementLine')),
        new OA\Property(property: 'meta', ref: '#/components/schemas/StatementPagination'),
    ],
)]
#[OA\Schema(
    schema: 'StatementResponse',
    type: 'object',
    required: ['success', 'message', 'data'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'message', type: 'string', example: 'Wallet statement retrieved successfully'),
        new OA\Property(property: 'data', ref: '#/components/schemas/StatementData'),
    ],
)]
#[OA\Schema(
    schema: 'ReconciliationChecks',
    type: 'object',
    properties: [
        new OA\Property(property: 'ledger_balanced', type: 'boolean', example: true),
        new OA\Property(property: 'wallet_balances_match', type: 'boolean', example: true),
        new OA\Property(property: 'holds_valid', type: 'boolean', example: true),
        new OA\Property(property: 'money_conserved', type: 'boolean', example: true),
    ],
)]
#[OA\Schema(
    schema: 'ReconciliationReport',
    type: 'object',
    description: 'JSON report written by `php artisan ledger:reconcile` (read-only).',
    required: [
        'generated_at',
        'accounts_checked',
        'wallets_checked',
        'payments_checked',
        'holds_checked',
        'transactions_checked',
        'discrepancies_found',
        'warnings',
        'discrepancies',
        'checks',
    ],
    properties: [
        new OA\Property(property: 'generated_at', type: 'string', format: 'date-time', example: '2026-07-16T18:00:00+00:00'),
        new OA\Property(property: 'accounts_checked', type: 'integer', example: 12),
        new OA\Property(property: 'wallets_checked', type: 'integer', example: 3),
        new OA\Property(property: 'payments_checked', type: 'integer', example: 5),
        new OA\Property(property: 'holds_checked', type: 'integer', example: 2),
        new OA\Property(property: 'transactions_checked', type: 'integer', example: 40),
        new OA\Property(property: 'discrepancies_found', type: 'integer', example: 0),
        new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string'), example: []),
        new OA\Property(property: 'discrepancies', type: 'array', items: new OA\Items(type: 'string'), example: []),
        new OA\Property(property: 'checks', ref: '#/components/schemas/ReconciliationChecks'),
        new OA\Property(property: 'report_path', type: 'string', nullable: true, example: 'storage/app/reconciliation/report-2026-07-16.json'),
    ],
)]
final class OpenApiSchemas {}
